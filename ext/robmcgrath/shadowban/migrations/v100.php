<?php

namespace robmcgrath\shadowban\migrations;

class v100 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return array('\phpbb\db\migration\data\v33x\v3319');
	}

	public function effectively_installed()
	{
		return $this->db_tools->sql_table_exists($this->table_prefix . 'shadowban_state');
	}

	public function update_schema()
	{
		return array(
			'add_tables' => array(
				$this->table_prefix . 'shadowban_state' => array(
					'COLUMNS' => array(
						'user_id' => array('UINT', 0),
						'is_active' => array('BOOL', 0),
						'ban_time' => array('UINT', 0),
						'ban_by' => array('UINT', 0),
						'reason' => array('TEXT_UNI', ''),
						'unban_time' => array('UINT', 0),
						'unban_by' => array('UINT', 0),
					),
					'PRIMARY_KEY' => 'user_id',
					'KEYS' => array(
						'is_active' => array('INDEX', array('is_active', 'user_id')),
					),
				),
				$this->table_prefix . 'shadowban_log' => array(
					'COLUMNS' => array(
						'log_id' => array('UINT', null, 'auto_increment'),
						'user_id' => array('UINT', 0),
						'action' => array('VCHAR:8', ''),
						'action_time' => array('UINT', 0),
						'moderator_id' => array('UINT', 0),
						'reason' => array('TEXT_UNI', ''),
					),
					'PRIMARY_KEY' => 'log_id',
					'KEYS' => array(
						'user_action_time' => array('INDEX', array('user_id', 'action_time')),
					),
				),
			),
		);
	}

	public function revert_schema()
	{
		return array(
			'drop_tables' => array(
				$this->table_prefix . 'shadowban_log',
				$this->table_prefix . 'shadowban_state',
			),
		);
	}

	public function update_data()
	{
		return array(
			array('permission.add', array('m_shadowban', true, 'm_approve')),
			array('permission.add', array('m_shadowban_view', true, 'm_approve')),
			array('permission.add', array('a_shadowban', true, 'a_extensions')),
			array('permission.permission_set', array('ROLE_ADMIN_FULL', 'a_shadowban')),
			array('permission.permission_set', array('ROLE_MOD_FULL', 'm_shadowban')),
			array('permission.permission_set', array('ROLE_MOD_FULL', 'm_shadowban_view')),
		);
	}

	public function revert_data()
	{
		return array(
			array('permission.remove', array('m_shadowban')),
			array('permission.remove', array('m_shadowban_view')),
			array('permission.remove', array('a_shadowban')),
		);
	}
}
