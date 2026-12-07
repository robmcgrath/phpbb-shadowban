<?php

namespace robmcgrath\shadowban\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class listener implements EventSubscriberInterface
{
	private $shadowban;
	private $db;
	private $controller_helper;
	private $language;
	private $user;

	public function __construct($shadowban, $db, $controller_helper, $language, $user)
	{
		$this->shadowban = $shadowban;
		$this->db = $db;
		$this->controller_helper = $controller_helper;
		$this->language = $language;
		$this->user = $user;
	}

	public static function getSubscribedEvents()
	{
		return array(
			'core.phpbb_content_visibility_get_visibility_sql_before' => 'filter_visibility_sql',
			'core.phpbb_content_visibility_get_forums_visibility_before' => 'filter_forums_visibility_sql',
			'core.phpbb_content_visibility_get_global_visibility_before' => 'filter_global_visibility_sql',
			'core.phpbb_content_visibility_is_visible' => 'filter_visible_row',
			'core.notification_manager_add_notifications_before' => 'suppress_notifications',
			'core.modify_submit_notification_data' => 'suppress_edit_notifications',
			'core.submit_pm_before' => 'suppress_pm_delivery',
			'core.submit_pm_after' => 'clean_shadow_pm_copy',
			'core.viewforum_modify_topics_data' => 'hide_topic_last_post_metadata',
			'core.viewtopic_before_f_read_check' => 'filter_topic_post_counts',
			'core.display_forums_before' => 'hide_forum_last_post_metadata',
			'core.display_forums_modify_forum_rows' => 'hide_subforum_unread_metadata',
			'core.memberlist_view_profile' => 'hide_profile_post_count',
			'core.memberlist_modify_view_profile_template_vars' => array(
				array('add_profile_link', 0),
				array('mask_profile_post_stats', 0),
			),
			'core.viewtopic_modify_post_row' => 'mark_staff_post',
		);
	}

	private function should_hide_author($user_id)
	{
		return (int) $user_id !== (int) $this->user->data['user_id']
			&& !$this->shadowban->can_view_hidden()
			&& $this->shadowban->is_shadowbanned($user_id);
	}

	public function filter_visibility_sql($event)
	{
		$where_sql = $event['where_sql'];
		$this->shadowban->append_visibility_sql($where_sql, $event['mode'], $event['table_alias']);
		$event['where_sql'] = $where_sql;
	}

	public function filter_forums_visibility_sql($event)
	{
		$where_sql = $event['where_sql'];
		$this->shadowban->append_visibility_sql($where_sql, $event['mode'], $event['table_alias']);
		$event['where_sql'] = $where_sql;
	}

	public function filter_global_visibility_sql($event)
	{
		$sql = $this->shadowban->global_visibility_sql(
			$event['mode'],
			$event['table_alias'],
			$event['exclude_forum_ids'],
			$event['approve_forums']
		);

		if ($sql !== '')
		{
			$event['visibility_sql_overwrite'] = $sql;
		}
	}

	public function filter_visible_row($event)
	{
		if (!$event['is_visible'] || $this->shadowban->can_view_hidden())
		{
			return;
		}

		$data = $event['data'];
		if ($event['mode'] === 'post'
			&& isset($data['topic_id'])
			&& $this->shadowban->is_topic_shadowbanned(
				$data['topic_id'],
				isset($data['poster_id']) ? $data['poster_id'] : 0
			))
		{
			$event['is_visible'] = false;
			return;
		}

		$author_key = ($event['mode'] === 'topic') ? 'topic_poster' : 'poster_id';
		if (isset($data[$author_key])
			&& (int) $data[$author_key] !== (int) $this->user->data['user_id']
			&& $this->shadowban->is_shadowbanned($data[$author_key]))
		{
			$event['is_visible'] = false;
		}
	}

	public function suppress_notifications($event)
	{
		$data = $event['data'];
		$author_id = 0;
		foreach (array('poster_id', 'from_user_id', 'author_id') as $key)
		{
			if (isset($data[$key]))
			{
				$author_id = (int) $data[$key];
				break;
			}
		}
		if ($author_id && $this->shadowban->is_shadowbanned($author_id))
		{
			$event['add_notifications_override'] = true;
			$event['notified_users'] = array();
		}
	}

	public function suppress_edit_notifications($event)
	{
		if (strpos($event['mode'], 'edit') !== 0)
		{
			return;
		}

		$notification_data = $event['notification_data'];
		$post_id = isset($notification_data['post_id']) ? (int) $notification_data['post_id'] : 0;
		$poster_id = 0;
		if ($post_id)
		{
			$sql = 'SELECT poster_id
				FROM ' . POSTS_TABLE . '
				WHERE post_id = ' . $post_id;
			$result = $this->db->sql_query($sql);
			$poster_id = (int) $this->db->sql_fetchfield('poster_id');
			$this->db->sql_freeresult($result);
		}

		if ($poster_id && $this->shadowban->is_shadowbanned($poster_id))
		{
			$notification_data['post_id'] = 0;
			$notification_data['topic_id'] = 0;
			$notification_data['forum_id'] = 0;
			$event['notification_data'] = $notification_data;
		}
	}

	public function suppress_pm_delivery($event)
	{
		$data = $event['data'];
		$sender_id = isset($data['from_user_id']) ? (int) $data['from_user_id'] : 0;
		if (!$sender_id || !$this->shadowban->is_shadowbanned($sender_id) || $event['mode'] === 'delete')
		{
			return;
		}

		$original_to = array();
		$original_bcc = array();
		$address_list = isset($data['address_list']) && is_array($data['address_list']) ? $data['address_list'] : array();
		foreach (array('u', 'g') as $type)
		{
			if (empty($address_list[$type]) || !is_array($address_list[$type]))
			{
				continue;
			}

			foreach ($address_list[$type] as $id => $field)
			{
				$entry = $type . '_' . (int) $id;
				if ($field === 'to')
				{
					$original_to[] = $entry;
				}
				else
				{
					$original_bcc[] = $entry;
				}
			}
		}

		$data['_shadowban_original_to'] = implode(':', $original_to);
		$data['_shadowban_original_bcc'] = implode(':', $original_bcc);
		$data['_shadowban_sender_id'] = $sender_id;
		$data['_shadowban_edited_msg_id'] = 0;
		if ($event['mode'] === 'edit')
		{
			$data['_shadowban_edited_msg_id'] = isset($data['msg_id']) ? (int) $data['msg_id'] : 0;
			$event['mode'] = 'post';
			$data['msg_id'] = 0;
		}

		$data['address_list'] = array(
			'u' => array($sender_id => 'to'),
			'g' => array(),
		);
		$event['data'] = $data;
	}

	public function clean_shadow_pm_copy($event)
	{
		$data = $event['data'];
		if (!isset($data['_shadowban_sender_id']))
		{
			return;
		}

		$msg_id = (int) $data['msg_id'];
		$sender_id = (int) $data['_shadowban_sender_id'];
		$sql = 'UPDATE ' . PRIVMSGS_TABLE . '
			SET to_address = \'' . $this->db->sql_escape($data['_shadowban_original_to']) . '\',
				bcc_address = \'' . $this->db->sql_escape($data['_shadowban_original_bcc']) . '\'
			WHERE msg_id = ' . $msg_id;
		$this->db->sql_query($sql);

		$sql = 'SELECT msg_id
			FROM ' . PRIVMSGS_TO_TABLE . '
			WHERE msg_id = ' . $msg_id . '
				AND user_id = ' . $sender_id . '
				AND folder_id = ' . PRIVMSGS_SENTBOX;
		$result = $this->db->sql_query($sql);
		$has_sent_copy = (bool) $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$has_sent_copy)
		{
			$sql = 'INSERT INTO ' . PRIVMSGS_TO_TABLE . ' ' .
				$this->db->sql_build_array('INSERT', array(
					'msg_id' => $msg_id,
					'user_id' => $sender_id,
					'author_id' => $sender_id,
					'folder_id' => PRIVMSGS_SENTBOX,
					'pm_new' => 0,
					'pm_unread' => 0,
					'pm_forwarded' => 0,
				));
			$this->db->sql_query($sql);
		}

		$sql = 'DELETE FROM ' . PRIVMSGS_TO_TABLE . '
			WHERE msg_id = ' . $msg_id . '
				AND user_id = ' . $sender_id . '
				AND folder_id = ' . PRIVMSGS_OUTBOX;
		$this->db->sql_query($sql);

		delete_pm($sender_id, array($msg_id), PRIVMSGS_NO_BOX);

		$edited_msg_id = (int) $data['_shadowban_edited_msg_id'];
		if ($edited_msg_id)
		{
			$sql = 'DELETE FROM ' . PRIVMSGS_TO_TABLE . '
				WHERE msg_id = ' . $edited_msg_id . '
					AND user_id = ' . $sender_id . '
					AND folder_id IN (' . PRIVMSGS_OUTBOX . ', ' . PRIVMSGS_SENTBOX . ')';
			$this->db->sql_query($sql);
		}
	}

	public function hide_topic_last_post_metadata($event)
	{
		$rowset = $event['rowset'];
		if (!$this->shadowban->can_view_hidden() && $this->shadowban->has_active_shadowbans())
		{
			$topic_counts = $this->shadowban->get_visible_topic_counts(array_keys($rowset));
			foreach ($rowset as $topic_id => $row)
			{
				$rowset[$topic_id] = $this->replace_topic_post_counts(
					$row,
					isset($topic_counts[$topic_id]) ? $topic_counts[$topic_id] : array()
				);
			}
		}

		foreach ($rowset as $topic_id => $row)
		{
			if (empty($row['topic_last_poster_id']) || !$this->should_hide_author($row['topic_last_poster_id']))
			{
				$rowset[$topic_id] = $row;
				continue;
			}

			$post = $this->shadowban->get_latest_visible_post((int) $topic_id);
			$rowset[$topic_id] = $this->replace_topic_last_post($row, $post);
		}
		$event['rowset'] = $rowset;
	}

	public function filter_topic_post_counts($event)
	{
		$topic_data = $event['topic_data'];
		if ($this->shadowban->can_view_hidden() || !$this->shadowban->has_active_shadowbans())
		{
			return;
		}

		$topic_counts = $this->shadowban->get_visible_topic_counts(array((int) $topic_data['topic_id']));
		$count = isset($topic_counts[$topic_data['topic_id']])
			? $topic_counts[$topic_data['topic_id']]
			: array();
		$event['topic_data'] = $this->replace_topic_post_counts($topic_data, $count);
	}

	private function replace_topic_post_counts($topic_data, $counts)
	{
		$topic_data['topic_posts_approved'] = isset($counts['approved']) ? $counts['approved'] : 0;
		$topic_data['topic_posts_unapproved'] = isset($counts['unapproved']) ? $counts['unapproved'] : 0;
		$topic_data['topic_posts_softdeleted'] = isset($counts['softdeleted']) ? $counts['softdeleted'] : 0;

		return $topic_data;
	}

	private function replace_topic_last_post($row, $post)
	{
		$row['topic_last_post_id'] = $post ? (int) $post['post_id'] : 0;
		$row['topic_last_post_time'] = $post ? (int) $post['post_time'] : 0;
		$row['topic_last_poster_id'] = $post ? (int) $post['poster_id'] : 0;
		$row['topic_last_poster_name'] = $post ? ($post['post_username'] ?: $post['username']) : '';
		$row['topic_last_poster_colour'] = $post ? $post['user_colour'] : '';
		$row['topic_last_post_subject'] = $post ? $post['post_subject'] : '';

		return $row;
	}

	public function hide_forum_last_post_metadata($event)
	{
		$hide_shadowbanned_content = !$this->shadowban->can_view_hidden()
			&& $this->shadowban->has_active_shadowbans();
		if (!$hide_shadowbanned_content)
		{
			return;
		}

		$forum_rows = $event['forum_rows'];
		foreach ($forum_rows as $forum_id => $row)
		{
			if (empty($row['left_id']) || empty($row['right_id'])
				|| !isset($row['forum_type']) || $row['forum_type'] != FORUM_POST)
			{
				continue;
			}

			$forum_ids = $this->shadowban->get_readable_forum_tree(
				$forum_id,
				$row['left_id'],
				$row['right_id']
			);
			$counts = $this->shadowban->get_visible_forum_counts($forum_ids);
			$row['forum_posts'] = $counts['posts'];
			$row['forum_topics'] = $counts['topics'];

			$post = $this->shadowban->get_latest_visible_post(0, $forum_ids);
			$last_post_is_hidden = !$post
				? !empty($row['forum_last_post_id'])
				: (int) (isset($row['forum_last_post_id']) ? $row['forum_last_post_id'] : 0) !== (int) $post['post_id'];
			if ($last_post_is_hidden)
			{
				if ($post)
				{
					$row['forum_last_post_id'] = (int) $post['post_id'];
					$row['forum_last_post_time'] = (int) $post['post_time'];
					$row['forum_last_poster_id'] = (int) $post['poster_id'];
					$row['forum_last_poster_name'] = $post['post_username'] ?: $post['username'];
					$row['forum_last_poster_colour'] = $post['user_colour'];
					$row['forum_last_post_subject'] = $post['post_subject'];
					$row['forum_id_last_post'] = (int) $post['forum_id'];
					$row['forum_password_last_post'] = $post['forum_password'];
					$row['orig_forum_last_post_time'] = (int) $post['post_time'];
				}
				else
				{
					$row['forum_last_post_id'] = 0;
					$row['forum_last_post_time'] = 0;
					$row['forum_last_poster_id'] = 0;
					$row['forum_last_poster_name'] = '';
					$row['forum_last_poster_colour'] = '';
					$row['forum_last_post_subject'] = '';
					$row['forum_id_last_post'] = (int) $forum_id;
					$row['forum_password_last_post'] = '';
					$row['orig_forum_last_post_time'] = 0;
				}
			}
			$forum_rows[$forum_id] = $row;
		}
		$event['forum_rows'] = $forum_rows;
	}

	public function hide_subforum_unread_metadata($event)
	{
		if ($this->shadowban->can_view_hidden() || !$this->shadowban->has_active_shadowbans())
		{
			return;
		}

		$forum_id = (int) $event['row']['forum_id'];
		$post = $this->shadowban->get_latest_visible_post(0, array($forum_id));
		$subforums = $event['subforums'];
		$parent_id = (int) $event['parent_id'];
		if (isset($subforums[$parent_id][$forum_id]))
		{
			$subforums[$parent_id][$forum_id]['orig_forum_last_post_time'] = $post ? (int) $post['post_time'] : 0;
			$event['subforums'] = $subforums;
		}
	}

	public function add_profile_link($event)
	{
		if (!$this->shadowban->can_manage())
		{
			return;
		}

		$template_ary = $event['template_ary'];
		$template_ary['U_SHADOWBAN_MANAGE'] = $this->controller_helper->route(
			'robmcgrath_shadowban_manage',
			array('user_id' => (int) $event['user_id'])
		);
		$this->language->add_lang('common', 'robmcgrath/shadowban');
		$template_ary['L_SHADOWBAN_MANAGE'] = $this->language->lang('SHADOWBAN_MANAGE');
		$event['template_ary'] = $template_ary;
	}

	public function hide_profile_post_count($event)
	{
		$member = $event['member'];
		$user_id = (int) $member['user_id'];
		if ($this->shadowban->can_view_hidden() || $user_id === (int) $this->user->data['user_id'])
		{
			return;
		}

		if ($this->shadowban->is_shadowbanned($user_id))
		{
			$member['user_posts'] = 0;
			$event['member'] = $member;
		}
	}

	public function mask_profile_post_stats($event)
	{
		$user_id = (int) $event['user_id'];
		if ($this->shadowban->can_view_hidden()
			|| $user_id === (int) $this->user->data['user_id']
			|| !$this->shadowban->is_shadowbanned($user_id))
		{
			return;
		}

		$template_ary = $event['template_ary'];
		$template_ary['POSTS'] = 0;
		$template_ary['POSTS_PCT'] = '';
		$template_ary['POSTS_DAY'] = '';
		$template_ary['POSTS_IN_QUEUE'] = 0;
		$template_ary['L_POSTS_IN_QUEUE'] = $this->language->lang('NUM_POSTS_IN_QUEUE', 0);
		$event['template_ary'] = $template_ary;
	}

	public function mark_staff_post($event)
	{
		if (!$this->shadowban->can_view_hidden() || (int) $event['poster_id'] === (int) $this->user->data['user_id'])
		{
			return;
		}

		if ($this->shadowban->is_shadowbanned($event['poster_id']))
		{
			$this->language->add_lang('common', 'robmcgrath/shadowban');
			$post_row = $event['post_row'];
			$post_row['S_SHADOWBANNED_POST'] = true;
			$event['post_row'] = $post_row;
		}
	}
}
