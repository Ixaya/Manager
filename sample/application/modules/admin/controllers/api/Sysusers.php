<?php

defined('BASEPATH') or exit('No direct script access allowed');

//  Created by Kevin Martinez on 29/08/24.
//  Copyright © 2024 Ixaya. All rights reserved.
//

class Sysusers extends APP_Rest_Controller
{
	public function __construct()
	{
		$this->group_methods['*']['level'] = LEVEL_ADMIN;
		// $this->group_methods['*']['group'] = GROUP_ADMIN;

		parent::__construct();
	}

	/**
	 * Paginated, cached user list.
	 */
	public function index_get(): void
	{
		$params = $this->build_list_params();

		$this->load->model('user');

		$validation_error = $this->user->get_list_validate($params);
		if ($validation_error !== null) {
			$this->response(['status' => 0, 'message' => $validation_error], REST_Controller::HTTP_BAD_REQUEST);
		}

		$this->load->driver('cache');
		$cache_key = mgr_cache_key("sysusersidx", $params);
		$users = $this->cache->get($cache_key);
		if (empty($users)) {
			$users = $this->user->get_list($params);

			if ($users === null) {
				$this->response(['status' => 0, 'message' => 'Failed to load users.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
			}

			$this->cache->save($cache_key, $users);
		}

		$response = [
			'status' => 1,
			'response' => [
				'users' => $users['data'],
				'total' => $users['total'],
				'filtered' => $users['filtered']
			]
		];

		$this->response($response, REST_Controller::HTTP_OK);
	}

	/**
	 * Registers a user and assigns a group.
	 */
	public function create_post(): void
	{
		$this->load->model('admin/user');

		$data = $this->post();

		if (empty($data)) {
			$this->response([
				'status' => 0,
				'message' => 'No data provided, please try again.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		$this->load->library('ion_auth');

		$identity_column = $this->ion_auth->get_identity_column();
		$identity = $this->post($identity_column);
		$email    = $this->post('email');
		$password = $this->post('password');

		// register() takes all three as strings; with identity `email` the list names two fields.
		$required_fields = array_unique([$identity_column, 'email', 'password']);
		foreach ([$identity, $email, $password] as $value) {
			if (!is_string($value) || $value === '') {
				$this->response([
					'status' => 0,
					'message' => 'Required fields: ' . implode(', ', $required_fields) . '.'
				], REST_Controller::HTTP_BAD_REQUEST);
			}
		}

		$roles = $this->get_requested_roles();

		$additional_data = [
			'first_name' => $this->post('first_name'),
			'last_name'  => $this->post('last_name'),
			'company'    => $this->post('company'),
			'phone'      => $this->post('phone'),
		];

		$user = $this->ion_auth->register($identity, $password, $email, $additional_data, $roles);
		if (!$user) {
			$this->response([
				'status' => 0,
				'message' => 'Something went wrong while creating the user. Please try again.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		if ($this->post('status') == 1) {
			$this->ion_auth->activate($user);
		}

		$this->response([
			'status' => 1,
			'message' => 'User created successfully.',
			'response' => ['id' => $user]
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Updates a user's profile and group.
	 */
	public function update_post(): void
	{
		$this->load->model('admin/user');

		$data = $this->post();

		if (empty($data)) {
			$this->response([
				'status' => 0,
				'message' => 'No data was provided, please try again.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		$id = $this->get_requested_user($this->post('id'))['id'];
		$roles = $this->get_requested_roles();

		// Before the status and role writes, which are not transactional: every field is written, so a
		// missing one clears its column or fails a NOT NULL one. A JSON body keeps its types: null clears.
		$fields = ['first_name', 'last_name', 'email', 'username', 'company', 'phone'];
		$input = $this->post();
		$data = [];
		foreach ($fields as $field) {
			$data[$field] = $this->post($field);
			$valid = in_array($field, ['email', 'username'], true)
				? is_string($data[$field]) && $data[$field] !== ''
				: $data[$field] === null || is_string($data[$field]);
			if (!array_key_exists($field, $input) || !$valid) {
				$this->response([
					'status' => 0,
					'message' => 'Required fields: ' . implode(', ', $fields) . '; email and username must not be empty.'
				], REST_Controller::HTTP_BAD_REQUEST);
			}
		}

		$status = $this->post('status');
		if (!in_array($status, [0, 1, '0', '1'], true)) {
			$this->response([
				'status' => 0,
				'message' => 'status must be 0 or 1.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		$newPassword = $this->post('password');
		if (!empty($newPassword)) {
			//if you use: ion_auth->update there is no need to encrypt it, else it will double crypt it.
			$data['password'] = $newPassword;
		}

		$this->load->library('ion_auth');
		if ((string) $status === '1') {
			$this->ion_auth->activate($id);
		} else {
			$this->ion_auth->deactivate($id);
		}


		$this->ion_auth->remove_from_group('', $id);
		if ($this->ion_auth->add_to_group($roles, $id) !== count($roles)) {
			$this->response([
				'status' => 0,
				'message' => "Something went wrong while updating the user's roles. Please try again."
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		if (!$this->ion_auth->update($id, $data)) {
			$this->response([
				'status' => 0,
				'message' => 'Something went wrong while updating the user. Please try again.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$this->response([
			'status' => 1,
			'message' => 'User updated successfully',
			'response' => ['id' => $id]
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Uploads a user's profile image; the user is named by the request `id`.
	 */
	public function image_post(): void
	{
		$id = $this->get_requested_user($this->post('id'))['id'];

		$image_data = $this->upload_image(
			relative_path: "media/user_profile/$id/",
			desired_file_name: 'image',
			delete_original: false,
			field_name: 'image',
			resolution: [250, 250],
			error: $error
		);
		if ($image_data === null) {
			$this->response([
				'status' => 0,
				'message' => strip_tags($error)
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		$saved = $this->user->update([
			'image_name' => $image_data['thumb_name'],
			'image_url' => $image_data['thumb_url'],
		], $id);
		if (!$saved) {
			$this->response([
				'status' => 0,
				'message' => 'Something went wrong while saving the image. Please try again.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$this->response([
			'status' => 1,
			'message' => 'Image uploaded successfully.',
			'response' => ['id' => $id]
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Resolves the user named by `$id`, a request value; answers 400 for an invalid id and 404 for an unknown user.
	 *
	 * @return array The full user record (not a response body); use its `id`, never the request value.
	 */
	private function get_requested_user(mixed $id): array
	{
		$this->load->model('admin/user');

		$id = mgr_validate_id($id);
		if ($id === null) {
			$this->response([
				'status' => 0,
				'message' => 'A valid user ID is required.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		$user = $this->user->get($id);
		if (empty($user)) {
			$this->response([
				'status' => 0,
				'message' => 'The user ID not found.'
			], REST_Controller::HTTP_NOT_FOUND);
		}

		return $user;
	}

	/**
	 * Resolves the request `role`, one group id or a list; answers 400 unless every id is valid and names a group.
	 *
	 * @return array<int, int> The distinct group ids.
	 */
	private function get_requested_roles(): array
	{
		$role = $this->post('role');

		$roles = [];
		foreach (is_array($role) ? $role : [$role] as $value) {
			$id = mgr_validate_id($value);
			if ($id === null) {
				$this->response(['status' => 0, 'message' => 'A valid role is required.'], REST_Controller::HTTP_BAD_REQUEST);
			}
			$roles[$id] = $id;
		}

		if ($roles === []) {
			$this->response(['status' => 0, 'message' => 'A valid role is required.'], REST_Controller::HTTP_BAD_REQUEST);
		}

		$this->load->library('ion_auth');
		foreach ($roles as $id) {
			if ($this->ion_auth->group($id)->row() === null) {
				$this->response(['status' => 0, 'message' => "The role {$id} was not found."], REST_Controller::HTTP_BAD_REQUEST);
			}
		}

		return array_values($roles);
	}

	/**
	 * Full user record: profile, API key counts, groups, login attempts.
	 */
	public function details_get(): void
	{
		$user = $this->get_requested_user($this->get('id'));

		$this->load->model(['user_key', 'login_attempt', 'ion_auth_model']);

		$api_keys = $this->user_key->count_by_user($user['id']);
		if ($api_keys === null) {
			log_message('error', "Sysusers: details_get() could not count the API keys of user {$user['id']}.");
			$this->response([
				'status' => 0,
				'message' => 'Failed to load the user.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$user_groups = $this->ion_auth_model->get_users_groups($user['id'])->result_array();
		$login_attempts = $this->login_attempt->get_by_user($user['id']);

		$response = [
			'id'          => $user['id'],
			'email'       => $user['email'],
			'username'    => $user['username'],
			'first_name'  => $user['first_name'],
			'last_name'   => $user['last_name'],
			'company'     => $user['company'],
			'phone'       => $user['phone'],
			'active'      => $user['active'],
			'image'       => $this->get_file_base64($user['image_url']),
			'user_groups' => array_map(
				static fn (array $g): array => ['id' => $g['id'], 'name' => $g['name']],
				$user_groups
			),
			'api_keys'    => $api_keys,
			'ip_address'  => $user['ip_address'],
			'last_update' => $user['last_update'],
			'login_attempts' => $login_attempts,
		];

		$this->response([
			'status' => 1,
			'message' => 'User',
			'response' => ['user' => $response]
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Clears login attempts for one username.
	 */
	public function clear_login_attempts_post(): void
	{
		$username =  $this->post('username');
		if (!empty($username)) {
			$this->load->library('ion_auth');
			$response = $this->ion_auth->clear_login_attempts($username);
			if (!empty($response)) {
				$this->response(['status' => 1, 'message' => 'Cleared successfully'], REST_Controller::HTTP_OK);
			}

			$this->response(['status' => 0, 'message' => 'Username not found.'], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->response(['status' => 0, 'message' => 'The username is required.'], REST_Controller::HTTP_BAD_REQUEST);
	}

	/**
	 * Deletes a user and the profile image their record names; other files in the user's directory stay.
	 */
	public function delete_post(): void
	{
		$user = $this->get_requested_user($this->post('id'));

		$this->load->library('ion_auth');
		if (!$this->ion_auth->delete_user($user['id'])) {
			log_message('error', "Sysusers: delete_user({$user['id']}) failed: " . json_encode($this->ion_auth->errors_array(langify: false)));
			$this->response([
				'status' => 0,
				'message' => 'Error deleting user'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		// image_url is written only by image_post(), so it is a storage URI the server built;
		// delete_file() logs its own failure, and the user is already gone, so the request still succeeds.
		if (!empty($user['image_url'])) {
			$this->load->library('upload_lib');
			$this->upload_lib->delete_file($user['image_url']);
		}

		$this->response([
			'status' => 1,
			'message' => 'User deleted successfully'
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Lists all Ion Auth groups.
	 */
	public function roles_get(): void
	{
		$this->load->library('ion_auth');
		$roles = $this->ion_auth->groups()->result();
		if (empty($roles)) {
			$this->response([
				'status' => 0,
				'message' => 'Error getting roles'
			], REST_Controller::HTTP_NOT_FOUND);
		}

		$this->response([
			'status' => 1,
			'message' => 'Success',
			'response' => $roles
		], REST_Controller::HTTP_OK);
	}
}
