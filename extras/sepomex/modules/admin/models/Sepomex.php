<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Sepomex extends MY_Model
{
	/**
	 * Every distinct state, by state id.
	 * @return ?array<int,array{id_estado:int,estado:string}>
	 */
	public function get_all_states(): ?array
	{
		return $this->get_all(
			fields: 'id_estado, estado',
			group_by: 'id_estado, estado',
			order_by: 'id_estado',
		);
	}

	/**
	 * Every distinct municipio in a state, by state id.
	 * @return ?array<int,array{id_municipio:int,municipio:string}>
	 */
	public function get_municipios_by_state_id(int $id_estado): ?array
	{
		return $this->get_all(
			fields: 'id_municipio, municipio',
			where: ['id_estado' => $id_estado],
			group_by: 'id_municipio, municipio',
			order_by: 'id_municipio',
		);
	}

	/**
	 * Every distinct municipio in a state, by state name.
	 * @return ?array<int,array{id_municipio:int,municipio:string}>
	 */
	public function get_municipios_by_state(string $estado): ?array
	{
		return $this->get_all(
			fields: 'id_municipio, municipio',
			where: ['estado' => $estado],
			group_by: 'id_municipio, municipio',
			order_by: 'id_municipio',
		);
	}

	/**
	 * Every state/municipio/asentamiento combination for a postal code.
	 * @return ?array<int,array{estado:string,municipio:string,asentamiento:string}>
	 */
	public function get_neighborhoods_by_cp(string $cp): ?array
	{
		return $this->get_all(
			fields: 'estado, municipio, asentamiento',
			where: ['cp' => $cp],
			group_by: 'estado, municipio, asentamiento',
			order_by: 'estado, municipio, asentamiento',
		);
	}

	/**
	 * Every distinct asentamiento in a municipio.
	 * @return ?array<int,array{asentamiento:string}>
	 */
	public function get_neighborhoods_by_municipio(string $municipio): ?array
	{
		return $this->get_all(
			fields: 'asentamiento',
			where: ['municipio' => $municipio],
			group_by: 'asentamiento',
			order_by: 'asentamiento ASC',
		);
	}

	/** First postal code matching a municipio/asentamiento pair, if any. */
	public function get_cp_by_municipio_and_asentamiento(string $municipio, string $asentamiento): ?string
	{
		$result = $this->get_all(
			fields: 'cp',
			where: ['municipio' => $municipio, 'asentamiento' => $asentamiento],
			limit: 1,
			order_by: 'cp ASC',
		);

		return $result[0]['cp'] ?? null;
	}
}
