<?php

defined('BASEPATH') or exit('No direct script access allowed');

//  Created by Kevin Martinez on 29/08/24.
//  Copyright © 2024 Ixaya. All rights reserved.
//

class Profile extends APP_Rest_Controller
{
	public function __construct()
	{
		$this->group_methods['*']['level'] = LEVEL_MEMBER;
		$this->methods['password_post']['log_protect'] = 'old_password';

		parent::__construct();
		$this->load->library('ion_auth');
	}

	public function index_get()
	{
		$this->load->model('user');

		$response = [];

		$response['profile'] = $this->get_profile();
		$this->response([
			'status' => 1,
			'message' => 'Profile retrieved successfully.',
			'response' => $response
		], REST_Controller::HTTP_OK);
	}

	public function edit_post()
	{
		$this->load->model('user');

		$response = [];

		// Answered before any write, so a client still sending a password learns it was not applied.
		$password = $this->post('password');
		if ($password !== null && $password !== '') {
			$this->response([
				'status' => 0,
				'message' => 'The password is changed through auth/api/profile/password.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		// The whole form is written, so every field must be sent: a missing one would clear its column,
		// or fail the NOT NULL `username`. A JSON body keeps its types, so null is an explicit clear.
		$fields = ['first_name', 'last_name', 'username', 'company', 'phone'];
		$input = $this->post();
		$data = [];
		foreach ($fields as $field) {
			$data[$field] = $this->post($field);
			$valid = $field === 'username'
				? is_string($data[$field]) && $data[$field] !== ''
				: $data[$field] === null || is_string($data[$field]);
			if (!array_key_exists($field, $input) || !$valid) {
				$this->response([
					'status' => 0,
					'message' => 'Required fields: ' . implode(', ', $fields) . '; username must not be empty.'
				], REST_Controller::HTTP_BAD_REQUEST);
			}
		}

		if (!$this->ion_auth->update($this->user_id, $data)) {
			$this->response([
				'status' => 0,
				'message' => 'Something went wrong while updating the profile. Please try again.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$response['profile'] = $this->get_profile();

		$this->response([
			'status' => 1,
			'response' => $response
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Changes the caller's own password; requires the current one.
	 *
	 * Wrong current passwords count toward the same lockout as login: 403 per miss, 429 while locked out.
	 */
	public function password_post(): void
	{
		$old_password = $this->post('old_password');
		$new_password = $this->post('password');
		if (!is_string($old_password) || $old_password === '' || !is_string($new_password) || $new_password === '') {
			$this->response([
				'status' => 0,
				'message' => 'The current and the new password are required.'
			], REST_Controller::HTTP_BAD_REQUEST);
		}

		// Identity from the caller's own row, so the attempt counter is the one login() checks.
		// change_password() neither checks nor counts attempts: keep the lockout check before it (no
		// hashing when locked out); its false counts as one attempt.
		$identity = $this->ion_auth->user($this->user_id)->row()->{$this->ion_auth->get_identity_column()};

		if ($this->ion_auth->is_max_login_attempts_exceeded($identity)) {
			$this->response([
				'status' => 0,
				'message' => 'Too many attempts. Please try again later.'
			], REST_Controller::HTTP_TOO_MANY_REQUESTS);
		}

		if (!$this->ion_auth->change_password($identity, $old_password, $new_password)) {
			$this->ion_auth->increase_login_attempts($identity);
			$this->response([
				'status' => 0,
				'message' => 'The current password is incorrect.'
			], REST_Controller::HTTP_FORBIDDEN);
		}

		$this->ion_auth->clear_login_attempts($identity);

		$this->response([
			'status' => 1,
			'message' => 'Password changed successfully.'
		], REST_Controller::HTTP_OK);
	}

	/**
	 * Uploads the caller's own profile image.
	 */
	public function image_post(): void
	{
		$this->load->model('user');

		$image_data = $this->upload_image(
			relative_path: "media/user_profile/$this->user_id/",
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
		], $this->user_id);
		if (!$saved) {
			$this->response([
				'status' => 0,
				'message' => 'Something went wrong while saving the image. Please try again.'
			], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
		}

		$this->response([
			'status' => 1,
			'message' => 'Image uploaded successfully.',
			'response' => ['image_url' => image_url($image_data['thumb_url'], 'https:')]
		], REST_Controller::HTTP_OK);
	}

	private function get_profile()
	{
		$user = $this->user->get($this->user_id);
		$user_groups = $this->ion_auth->get_users_groups($this->user_id)->row();

		if (!empty($user)) {
			return [
				'id' => $user['id'],
				'email' => $user['email'],
				'first_name' => $user['first_name'],
				'last_name' => $user['last_name'],
				'username' => $user['username'],
				'company' => $user['company'],
				'phone' => $user['phone'],
				'status' => $user['active'],
				'user_group' => $user_groups,
				'ip_address' => $user['ip_address'],
				'image_url' => $user['image_url'] ? image_url($user['image_url'], 'https:') : null,
				'last_update' => $user['last_update'],
			];
		}

		return null;
	}
}
