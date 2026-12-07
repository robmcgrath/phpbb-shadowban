<?php

require_once __DIR__ . '/../../ext/robmcgrath/shadowban/service/shadowban_service.php';
require_once __DIR__ . '/../../ext/robmcgrath/shadowban/event/listener.php';

class shadowban_integration_auth
{
	public $permissions = array();

	public function acl_get($permission)
	{
		if ($permission === 'f_read')
		{
			return true;
		}

		return !empty($this->permissions[$permission]);
	}
}

class shadowban_integration_user
{
	public $data;

	public function __construct($user_id)
	{
		$this->data = array('user_id' => $user_id);
	}
}

class shadowban_integration_notification_manager
{
	public $deleted = array();

	public function delete_notifications($types, $item_ids)
	{
		$this->deleted[] = array($types, $item_ids);
	}
}

class shadowban_integration_container
{
	private $notifications;

	public function __construct($notifications)
	{
		$this->notifications = $notifications;
	}

	public function get($service)
	{
		if ($service === 'notification_manager')
		{
			return $this->notifications;
		}

		throw new \RuntimeException('Unexpected phpBB service request: ' . $service);
	}
}

class shadowban_integration_dispatcher
{
	public function trigger_event($event_name, $event_data)
	{
		return $event_data;
	}
}

class shadowban_database_test extends phpbb_database_test_case
{
	private $db;
	private $auth;
	private $notifications;

	static protected function setup_extensions()
	{
		return array('robmcgrath/shadowban');
	}

	public function getDataSet()
	{
		return new PHPUnit\DbUnit\DataSet\DefaultDataSet(array());
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->db = $this->new_dbal();
		$this->auth = new shadowban_integration_auth();
		$this->notifications = new shadowban_integration_notification_manager();

		$this->insert_row(USERS_TABLE, array(
			'user_id' => 7,
			'username' => 'ordinary',
			'user_colour' => '',
		));
		$this->insert_row(USERS_TABLE, array(
			'user_id' => 8,
			'username' => 'another',
			'user_colour' => '',
		));
		$this->insert_row(USERS_TABLE, array(
			'user_id' => 42,
			'username' => 'shadowbanned',
			'user_colour' => '',
		));
		$this->insert_row(FORUMS_TABLE, array(
			'forum_id' => 2,
			'forum_name' => 'Integration test',
			'forum_type' => FORUM_POST,
			'left_id' => 1,
			'right_id' => 2,
		));

		$this->insert_row(TOPICS_TABLE, array(
			'topic_id' => 10,
			'forum_id' => 2,
			'topic_poster' => 42,
			'topic_visibility' => ITEM_APPROVED,
		));
		$this->insert_row(TOPICS_TABLE, array(
			'topic_id' => 20,
			'forum_id' => 2,
			'topic_poster' => 7,
			'topic_visibility' => ITEM_APPROVED,
		));
		$this->insert_post(100, 10, 42, 100);
		$this->insert_post(101, 10, 7, 400);
		$this->insert_post(200, 20, 7, 150);
		$this->insert_post(201, 20, 8, 250);
	}

	public function test_hidden_topic_visibility_pm_notifications_and_management()
	{
		$service = $this->create_service(7);
		$this->assertTrue($service->shadowban(42, 7, 'integration reason'));
		$this->assertTrue($service->is_shadowbanned(42));
		$this->assertNotEmpty($this->notifications->deleted);

		$post_visibility = $service->visibility_predicate('post', 'p.');
		$sql = 'SELECT p.post_id
			FROM ' . POSTS_TABLE . ' p
			WHERE ' . $post_visibility . '
			ORDER BY p.post_id';
		$result = $this->db->sql_query($sql);
		$this->assertSame(array(200, 201), array_map('intval', array_column($this->db->sql_fetchrowset($result), 'post_id')));
		$this->db->sql_freeresult($result);
		$sql = 'SELECT post_id FROM ' . POSTS_TABLE . '
			WHERE ' . $service->visibility_predicate('post', '') . '
			ORDER BY post_id';
		$result = $this->db->sql_query($sql);
		$this->assertSame(array(200, 201), array_map('intval', array_column($this->db->sql_fetchrowset($result), 'post_id')));
		$this->db->sql_freeresult($result);

		$latest_post = $service->get_latest_visible_post(0, array(2));
		$this->assertSame(201, (int) $latest_post['post_id'], 'A hidden topic reply must not affect the forum last-post row.');
		$this->assertSame(array('posts' => 2, 'topics' => 1), $service->get_visible_forum_counts(array(2)));
		$this->assertSame(array(20 => array('approved' => 2, 'unapproved' => 0, 'softdeleted' => 0)), $service->get_visible_topic_counts(array(10, 20)));

		$forum_listener = $this->create_listener($service, 7);
		$forum_event = new ArrayObject(array(
			'forum_rows' => array(
				2 => array(
					'left_id' => 1,
					'right_id' => 2,
					'forum_type' => FORUM_POST,
					'forum_last_post_id' => 101,
					'forum_last_post_time' => 400,
					'forum_last_poster_id' => 7,
					'forum_last_poster_name' => 'ordinary',
					'forum_last_poster_colour' => '',
					'forum_last_post_subject' => 'Hidden topic reply',
					'forum_id_last_post' => 2,
					'forum_password_last_post' => '',
					'orig_forum_last_post_time' => 400,
				),
			),
		));
		$forum_listener->hide_forum_last_post_metadata($forum_event);
		$this->assertSame(
			201,
			$forum_event['forum_rows'][2]['forum_last_post_id'],
			'An ordinary reply inside a shadowbanned starter’s topic must not leak via forum last-post metadata.'
		);
		$subforum_event = new ArrayObject(array(
			'row' => array('forum_id' => 2, 'forum_last_poster_id' => 7),
			'parent_id' => 1,
			'subforums' => array(
				1 => array(2 => array('orig_forum_last_post_time' => 400)),
			),
		));
		$forum_listener->hide_subforum_unread_metadata($subforum_event);
		$this->assertSame(
			250,
			$subforum_event['subforums'][1][2]['orig_forum_last_post_time'],
			'Subforum unread metadata must also exclude replies inside hidden topics.'
		);

		$own_topic_service = $this->create_service(42);
		$this->assertSame(
			array('posts' => 4, 'topics' => 2),
			$own_topic_service->get_visible_forum_counts(array(2)),
			'The shadowbanned user must retain visibility of their own topic, replies, and other visible content.'
		);
		$own_topic_visibility = $own_topic_service->visibility_predicate('post', 'p.');
		$result = $this->db->sql_query('SELECT p.post_id FROM ' . POSTS_TABLE . ' p WHERE ' . $own_topic_visibility . ' ORDER BY p.post_id');
		$this->assertSame(array(100, 101, 200, 201), array_map('intval', array_column($this->db->sql_fetchrowset($result), 'post_id')));
		$this->db->sql_freeresult($result);

		$listener = $this->create_listener($service, 7);
		$visible_row = new ArrayObject(array(
			'mode' => 'post',
			'is_visible' => true,
			'data' => array('poster_id' => 7, 'topic_id' => 10),
		));
		$listener->filter_visible_row($visible_row);
		$this->assertFalse($visible_row['is_visible'], 'Row-level checks must also hide ordinary replies in hidden topics.');

		$own_post_service = $this->create_service(42);
		$own_post_listener = $this->create_listener($own_post_service, 42);
		$own_post_row = new ArrayObject(array(
			'mode' => 'post',
			'is_visible' => true,
			'data' => array('poster_id' => 42, 'topic_id' => 10),
		));
		$own_post_listener->filter_visible_row($own_post_row);
		$this->assertTrue($own_post_row['is_visible'], 'A shadowbanned author must retain visibility of their own post in another hidden topic.');

		$notification_event = new ArrayObject(array(
			'data' => array('from_user_id' => 42),
			'add_notifications_override' => false,
			'notified_users' => array(),
		));
		$listener->suppress_notifications($notification_event);
		$this->assertTrue($notification_event['add_notifications_override'], 'No notification method or email should run for a shadowbanned sender.');
		$this->assertSame(array(), $notification_event['notified_users']);

		$this->insert_row(PRIVMSGS_TABLE, array(
			'msg_id' => 501,
			'author_id' => 42,
			'message_time' => 500,
			'message_subject' => 'Suppressed message',
			'message_text' => 'Private content',
			'to_address' => 'u_42',
			'bcc_address' => '',
		));
		$this->insert_pm_recipient(501, 42, PRIVMSGS_NO_BOX, 1, 1);
		$this->insert_pm_recipient(501, 42, PRIVMSGS_OUTBOX, 0, 0);
		$pm_event = new ArrayObject(array(
			'mode' => 'post',
			'data' => array(
				'from_user_id' => 42,
				'address_list' => array('u' => array(7 => 'to'), 'g' => array()),
			),
		));
		$listener->suppress_pm_delivery($pm_event);
		$this->assertSame(array('u' => array(42 => 'to'), 'g' => array()), $pm_event['data']['address_list']);
		$this->assertSame('u_7', $pm_event['data']['_shadowban_original_to']);
		$pm_event['data']['msg_id'] = 501;

		global $db, $phpbb_container, $phpbb_dispatcher, $user, $phpbb_root_path;
		require_once $phpbb_root_path . 'includes/functions_privmsgs.php';
		$db = $this->db;
		$user = new shadowban_integration_user(42);
		$user->data['user_new_privmsg'] = 1;
		$user->data['user_unread_privmsg'] = 1;
		$phpbb_container = new shadowban_integration_container($this->notifications);
		$phpbb_dispatcher = new shadowban_integration_dispatcher();
		$listener->clean_shadow_pm_copy($pm_event);

		$result = $this->db->sql_query('SELECT user_id, folder_id FROM ' . PRIVMSGS_TO_TABLE . ' WHERE msg_id = 501');
		$sent_rows = $this->db->sql_fetchrowset($result);
		$this->assertSame(1, count($sent_rows));
		$this->assertSame(42, (int) $sent_rows[0]['user_id']);
		$this->assertSame(PRIVMSGS_SENTBOX, (int) $sent_rows[0]['folder_id']);
		$this->db->sql_freeresult($result);
		$result = $this->db->sql_query('SELECT to_address, bcc_address FROM ' . PRIVMSGS_TABLE . ' WHERE msg_id = 501');
		$this->assertSame(array('to_address' => 'u_7', 'bcc_address' => ''), $this->db->sql_fetchrow($result));
		$this->db->sql_freeresult($result);

		$this->auth->permissions['m_shadowban'] = true;
		$this->assertTrue($service->can_manage());
		$this->auth->permissions['m_shadowban_view'] = true;
		$this->assertTrue($service->can_view_hidden());
		$this->assertTrue($service->unshadowban(42, 7, 'review complete'));
		$this->assertFalse($service->is_shadowbanned(42));
		$result = $this->db->sql_query('SELECT COUNT(*) AS count FROM phpbb_shadowban_log WHERE user_id = 42');
		$this->assertSame(2, (int) $this->db->sql_fetchfield('count', false, $result));
		$this->db->sql_freeresult($result);
		$this->assertSame(4, count($this->visible_post_ids($this->create_service(7))));
	}

	private function create_service($user_id)
	{
		return new \robmcgrath\shadowban\service\shadowban_service(
			$this->db,
			$this->auth,
			new shadowban_integration_user($user_id),
			new stdClass(),
			$this->notifications,
			'phpbb_'
		);
	}

	private function create_listener($service, $user_id)
	{
		return new \robmcgrath\shadowban\event\listener(
			$service,
			$this->db,
			new stdClass(),
			new stdClass(),
			new shadowban_integration_user($user_id)
		);
	}

	private function insert_post($post_id, $topic_id, $poster_id, $post_time)
	{
		$this->insert_row(POSTS_TABLE, array(
			'post_id' => $post_id,
			'topic_id' => $topic_id,
			'forum_id' => 2,
			'poster_id' => $poster_id,
			'post_visibility' => ITEM_APPROVED,
			'post_time' => $post_time,
			'post_subject' => 'Test post',
			'post_username' => '',
		));
	}

	private function insert_pm_recipient($msg_id, $user_id, $folder_id, $pm_new, $pm_unread)
	{
		$this->insert_row(PRIVMSGS_TO_TABLE, array(
			'msg_id' => $msg_id,
			'user_id' => $user_id,
			'author_id' => $user_id,
			'folder_id' => $folder_id,
			'pm_new' => $pm_new,
			'pm_unread' => $pm_unread,
			'pm_forwarded' => 0,
		));
	}

	private function insert_row($table, $row)
	{
		$this->db->sql_query('INSERT INTO ' . $table . ' ' . $this->db->sql_build_array('INSERT', $row));
	}

	private function visible_post_ids($service)
	{
		$sql = 'SELECT p.post_id FROM ' . POSTS_TABLE . ' p
			WHERE ' . $service->visibility_predicate('post', 'p.') . '
			ORDER BY p.post_id';
		$result = $this->db->sql_query($sql);
		$post_ids = array_map('intval', array_column($this->db->sql_fetchrowset($result), 'post_id'));
		$this->db->sql_freeresult($result);

		return $post_ids;
	}
}
