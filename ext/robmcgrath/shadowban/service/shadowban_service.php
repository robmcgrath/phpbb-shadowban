<?php

namespace robmcgrath\shadowban\service;

class shadowban_service
{
	private $db;
	private $auth;
	private $user;
	private $cache;
	private $notification_manager;
	private $table_prefix;
	private $active_users;
	private $topic_authors;

	public function __construct($db, $auth, $user, $cache, $notification_manager, $table_prefix)
	{
		$this->db = $db;
		$this->auth = $auth;
		$this->user = $user;
		$this->cache = $cache;
		$this->notification_manager = $notification_manager;
		$this->table_prefix = $table_prefix;
	}

	public function can_manage()
	{
		return $this->auth->acl_get('m_shadowban') || $this->auth->acl_get('a_shadowban');
	}

	public function can_view_hidden()
	{
		return $this->auth->acl_get('m_shadowban_view') || $this->auth->acl_get('a_shadowban');
	}

	public function is_shadowbanned($user_id)
	{
		$user_id = (int) $user_id;
		if ($user_id <= 0)
		{
			return false;
		}

		$this->load_active_users();

		return isset($this->active_users[$user_id]);
	}

	public function has_active_shadowbans()
	{
		$this->load_active_users();

		return !empty($this->active_users);
	}

	private function load_active_users()
	{
		if ($this->active_users === null)
		{
			$active_users = array();
			$sql = 'SELECT user_id
				FROM ' . $this->table_prefix . 'shadowban_state
				WHERE is_active = 1';
			$result = $this->db->sql_query($sql);
			while ($row = $this->db->sql_fetchrow($result))
			{
				$active_users[] = (int) $row['user_id'];
			}
			$this->db->sql_freeresult($result);

			$this->active_users = array_fill_keys($active_users, true);
		}
	}

	public function visibility_predicate($mode, $table_alias)
	{
		if (!in_array($mode, array('post', 'topic'), true) || $this->can_view_hidden())
		{
			return '';
		}

		$author_field = $table_alias . (($mode === 'topic') ? 'topic_poster' : 'poster_id');
		$not_shadowbanned = 'NOT EXISTS (
			SELECT 1
			FROM ' . $this->table_prefix . 'shadowban_state sb
			WHERE sb.user_id = ' . $author_field . '
				AND sb.is_active = 1
		)';
		$user_id = (int) $this->user->data['user_id'];

		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			$author_visibility = '(' . $author_field . ' = ' . $user_id . ' OR ' . $not_shadowbanned . ')';
		}
		else
		{
			$author_visibility = '(' . $not_shadowbanned . ')';
		}

		if ($mode === 'post')
		{
			return '(' . $author_visibility . ' AND ' . $this->topic_visibility_for_post($table_alias) . ')';
		}

		return $author_visibility;
	}

	public function is_topic_shadowbanned($topic_id, $post_author_id = 0)
	{
		$topic_id = (int) $topic_id;
		if ($topic_id <= 0)
		{
			return false;
		}

		if ($this->topic_authors === null)
		{
			$this->topic_authors = array();
		}
		if (!array_key_exists($topic_id, $this->topic_authors))
		{
			$sql = 'SELECT topic_poster
				FROM ' . TOPICS_TABLE . '
				WHERE topic_id = ' . $topic_id;
			$result = $this->db->sql_query($sql);
			$this->topic_authors[$topic_id] = (int) $this->db->sql_fetchfield('topic_poster');
			$this->db->sql_freeresult($result);
		}

		$user_id = (int) $this->user->data['user_id'];
		if ($user_id > 0 && $user_id !== ANONYMOUS && (int) $post_author_id === $user_id)
		{
			return false;
		}

		$topic_poster = $this->topic_authors[$topic_id];
		return $topic_poster !== $user_id
			&& $this->is_shadowbanned($topic_poster);
	}

	private function topic_visibility_for_post($post_alias)
	{
		$post_alias = rtrim($post_alias, '.');
		$post_table = $post_alias !== '' ? $post_alias : POSTS_TABLE;
		$post_topic_field = $post_table . '.topic_id';
		$post_author_field = $post_alias !== '' ? $post_alias . '.poster_id' : 'poster_id';
		$hidden_topic = 'NOT EXISTS (
			SELECT 1
			FROM ' . TOPICS_TABLE . ' hidden_topic
			JOIN ' . $this->table_prefix . 'shadowban_state sb_topic
				ON sb_topic.user_id = hidden_topic.topic_poster
				AND sb_topic.is_active = 1
			WHERE hidden_topic.topic_id = ' . $post_topic_field . '
		)';
		$user_id = (int) $this->user->data['user_id'];
		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			$own_topic = 'EXISTS (
				SELECT 1
				FROM ' . TOPICS_TABLE . ' own_topic
				WHERE own_topic.topic_id = ' . $post_topic_field . '
					AND own_topic.topic_poster = ' . $user_id . '
			)';

			return '(' . $post_author_field . ' = ' . $user_id . ' OR ' . $own_topic . ' OR ' . $hidden_topic . ')';
		}

		return $hidden_topic;
	}

	private function topic_visibility_for_topic($topic_alias)
	{
		$not_shadowbanned = 'NOT EXISTS (
			SELECT 1
			FROM ' . $this->table_prefix . 'shadowban_state sb_topic
			WHERE sb_topic.user_id = ' . $topic_alias . '.topic_poster
				AND sb_topic.is_active = 1
		)';
		$user_id = (int) $this->user->data['user_id'];
		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			return '(' . $topic_alias . '.topic_poster = ' . $user_id . ' OR ' . $not_shadowbanned . ')';
		}

		return $not_shadowbanned;
	}

	public function append_visibility_sql(&$where_sql, $mode, $table_alias)
	{
		$predicate = $this->visibility_predicate($mode, $table_alias);
		if ($predicate !== '')
		{
			$where_sql .= $predicate . ' AND ';
		}
	}

	public function global_visibility_sql($mode, $table_alias, $exclude_forum_ids, $approve_forums)
	{
		$predicate = $this->visibility_predicate($mode, $table_alias);
		if ($predicate === '')
		{
			return '';
		}

		$forum_field = $table_alias . 'forum_id';
		$visibility_field = $table_alias . $mode . '_visibility';
		$branches = array(
			'(' . $this->db->sql_in_set($forum_field, $exclude_forum_ids, true, true) .
				' AND ' . $visibility_field . ' = ' . ITEM_APPROVED . ')',
		);
		if (!empty($approve_forums))
		{
			$branches[] = $this->db->sql_in_set($forum_field, $approve_forums);
		}

		return '((' . implode(' OR ', $branches) . ') AND ' . $predicate . ')';
	}

	public function get_state($user_id)
	{
		$sql = 'SELECT *
			FROM ' . $this->table_prefix . 'shadowban_state
			WHERE user_id = ' . (int) $user_id;
		$result = $this->db->sql_query($sql);
		$state = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $state ?: array(
			'user_id' => 0,
			'is_active' => 0,
			'ban_time' => 0,
			'ban_by' => 0,
			'reason' => '',
			'unban_time' => 0,
			'unban_by' => 0,
		);
	}

	public function get_user($user_id)
	{
		$sql = 'SELECT user_id, username, user_colour
			FROM ' . USERS_TABLE . '
			WHERE user_id = ' . (int) $user_id . '
				AND user_id <> ' . ANONYMOUS;
		$result = $this->db->sql_query($sql);
		$user = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $user;
	}

	public function get_history($user_id)
	{
		$sql = 'SELECT l.action, l.action_time, l.reason, u.username, u.user_colour
			FROM ' . $this->table_prefix . 'shadowban_log l
			LEFT JOIN ' . USERS_TABLE . ' u
				ON u.user_id = l.moderator_id
			WHERE l.user_id = ' . (int) $user_id . '
			ORDER BY l.action_time DESC, l.log_id DESC';
		$result = $this->db->sql_query_limit($sql, 50);
		$history = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$history[] = $row;
		}
		$this->db->sql_freeresult($result);

		return $history;
	}

	public function get_latest_visible_post($topic_id = 0, $forum_ids = array())
	{
		$where = array('p.post_visibility = ' . ITEM_APPROVED);
		if ($topic_id)
		{
			$where[] = 'p.topic_id = ' . (int) $topic_id;
		}
		else
		{
			$forum_ids = array_unique(array_map('intval', $forum_ids));
			if (!$forum_ids)
			{
				return false;
			}
			$where[] = $this->db->sql_in_set('p.forum_id', $forum_ids);
		}

		$author_visibility = 'NOT EXISTS (
			SELECT 1
			FROM ' . $this->table_prefix . 'shadowban_state sb
			WHERE sb.user_id = p.poster_id
				AND sb.is_active = 1
		)';
		$user_id = (int) $this->user->data['user_id'];
		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			$author_visibility = '(p.poster_id = ' . $user_id . ' OR ' . $author_visibility . ')';
		}
		$where[] = $author_visibility;
		$where[] = $this->topic_visibility_for_post('p');

		$sql = 'SELECT p.post_id, p.topic_id, p.forum_id, p.poster_id, p.post_time,
				p.post_subject, p.post_username, u.username, u.user_colour, f.forum_password
			FROM ' . POSTS_TABLE . ' p
			LEFT JOIN ' . USERS_TABLE . ' u
				ON u.user_id = p.poster_id
			LEFT JOIN ' . FORUMS_TABLE . ' f
				ON f.forum_id = p.forum_id
			WHERE ' . implode(' AND ', $where) . '
			ORDER BY p.post_time DESC, p.post_id DESC';
		$result = $this->db->sql_query_limit($sql, 1);
		$post = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $post ?: false;
	}

	public function get_readable_forum_tree($forum_id, $left_id, $right_id)
	{
		$sql = 'SELECT forum_id
			FROM ' . FORUMS_TABLE . '
			WHERE left_id >= ' . (int) $left_id . '
				AND right_id <= ' . (int) $right_id . '
				AND forum_type = ' . FORUM_POST;
		$result = $this->db->sql_query($sql);
		$forum_ids = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$forum_id = (int) $row['forum_id'];
			if ($this->auth->acl_get('f_read', $forum_id))
			{
				$forum_ids[] = $forum_id;
			}
		}
		$this->db->sql_freeresult($result);

		return $forum_ids;
	}

	public function get_visible_forum_counts($forum_ids)
	{
		$forum_ids = array_unique(array_map('intval', $forum_ids));
		if (!$forum_ids)
		{
			return array('posts' => 0, 'topics' => 0);
		}

		$user_id = (int) $this->user->data['user_id'];
		$post_author_visibility = 'NOT EXISTS (
			SELECT 1
			FROM ' . $this->table_prefix . 'shadowban_state sb
			WHERE sb.user_id = p.poster_id
				AND sb.is_active = 1
		)';
		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			$post_author_visibility = '(p.poster_id = ' . $user_id . ' OR ' . $post_author_visibility . ')';
		}
		$post_topic_visibility = $this->topic_visibility_for_post('p');
		$topic_author_visibility = $this->topic_visibility_for_topic('t');
		$sql = 'SELECT
				(SELECT COUNT(*)
					FROM ' . POSTS_TABLE . ' p
					WHERE ' . $this->db->sql_in_set('p.forum_id', $forum_ids) . '
						AND p.post_visibility = ' . ITEM_APPROVED . '
						AND ' . $post_author_visibility . '
						AND ' . $post_topic_visibility . ') AS post_count,
				(SELECT COUNT(*)
					FROM ' . TOPICS_TABLE . ' t
					WHERE ' . $this->db->sql_in_set('t.forum_id', $forum_ids) . '
						AND t.topic_visibility = ' . ITEM_APPROVED . '
						AND ' . $topic_author_visibility . ') AS topic_count';
		$result = $this->db->sql_query($sql);
		$counts = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return array(
			'posts' => (int) $counts['post_count'],
			'topics' => (int) $counts['topic_count'],
		);
	}

	public function get_visible_topic_counts($topic_ids)
	{
		$topic_ids = array_unique(array_map('intval', $topic_ids));
		if (!$topic_ids)
		{
			return array();
		}

		$author_visibility = 'NOT EXISTS (
			SELECT 1
			FROM ' . $this->table_prefix . 'shadowban_state sb
			WHERE sb.user_id = p.poster_id
				AND sb.is_active = 1
		)';
		$user_id = (int) $this->user->data['user_id'];
		if ($user_id > 0 && $user_id != ANONYMOUS)
		{
			$author_visibility = '(p.poster_id = ' . $user_id . ' OR ' . $author_visibility . ')';
		}
		$topic_visibility = $this->topic_visibility_for_post('p');

		$sql = 'SELECT p.topic_id,
				SUM(CASE WHEN p.post_visibility = ' . ITEM_APPROVED . ' THEN 1 ELSE 0 END) AS approved_count,
				SUM(CASE WHEN p.post_visibility IN (' . ITEM_UNAPPROVED . ', ' . ITEM_REAPPROVE . ') THEN 1 ELSE 0 END) AS unapproved_count,
				SUM(CASE WHEN p.post_visibility = ' . ITEM_DELETED . ' THEN 1 ELSE 0 END) AS softdeleted_count
			FROM ' . POSTS_TABLE . ' p
			WHERE ' . $this->db->sql_in_set('p.topic_id', $topic_ids) . '
				AND ' . $author_visibility . '
				AND ' . $topic_visibility . '
			GROUP BY p.topic_id';
		$result = $this->db->sql_query($sql);
		$counts = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$counts[(int) $row['topic_id']] = array(
				'approved' => (int) $row['approved_count'],
				'unapproved' => (int) $row['unapproved_count'],
				'softdeleted' => (int) $row['softdeleted_count'],
			);
		}
		$this->db->sql_freeresult($result);

		return $counts;
	}

	public function shadowban($user_id, $moderator_id, $reason)
	{
		$user_id = (int) $user_id;
		$moderator_id = (int) $moderator_id;
		$state = $this->get_state($user_id);
		if ((int) $state['is_active'])
		{
			return false;
		}

		$now = time();
		$this->db->sql_transaction('begin');
		if ((int) $state['user_id'] > 0)
		{
			$sql = 'UPDATE ' . $this->table_prefix . 'shadowban_state
				SET ' . $this->db->sql_build_array('UPDATE', array(
					'is_active' => 1,
					'ban_time' => $now,
					'ban_by' => $moderator_id,
					'reason' => $reason,
					'unban_time' => 0,
					'unban_by' => 0,
				)) . '
				WHERE user_id = ' . $user_id;
		}
		else
		{
			$sql = 'INSERT INTO ' . $this->table_prefix . 'shadowban_state ' .
				$this->db->sql_build_array('INSERT', array(
					'user_id' => $user_id,
					'is_active' => 1,
					'ban_time' => $now,
					'ban_by' => $moderator_id,
					'reason' => $reason,
					'unban_time' => 0,
					'unban_by' => 0,
				));
		}
		$this->db->sql_query($sql);
		$this->add_history($user_id, 'ban', $moderator_id, $now, $reason);
		$this->db->sql_transaction('commit');
		$this->purge_author_notifications($user_id);
		$this->invalidate_cache();

		return true;
	}

	public function unshadowban($user_id, $moderator_id, $reason)
	{
		$user_id = (int) $user_id;
		$moderator_id = (int) $moderator_id;
		$state = $this->get_state($user_id);
		if (!(int) $state['is_active'])
		{
			return false;
		}

		$now = time();
		$this->db->sql_transaction('begin');
		$sql = 'UPDATE ' . $this->table_prefix . 'shadowban_state
			SET ' . $this->db->sql_build_array('UPDATE', array(
				'is_active' => 0,
				'unban_time' => $now,
				'unban_by' => $moderator_id,
			)) . '
			WHERE user_id = ' . $user_id . '
				AND is_active = 1';
		$this->db->sql_query($sql);
		$this->add_history($user_id, 'unban', $moderator_id, $now, $reason);
		$this->db->sql_transaction('commit');
		$this->invalidate_cache();

		return true;
	}

	private function add_history($user_id, $action, $moderator_id, $time, $reason)
	{
		$sql = 'INSERT INTO ' . $this->table_prefix . 'shadowban_log ' .
			$this->db->sql_build_array('INSERT', array(
				'user_id' => (int) $user_id,
				'action' => $action,
				'action_time' => (int) $time,
				'moderator_id' => (int) $moderator_id,
				'reason' => $reason,
			));
		$this->db->sql_query($sql);
	}

	private function purge_author_notifications($user_id)
	{
		$notification_types = array(
			'notification.type.post',
			'notification.type.quote',
			'notification.type.bookmark',
			'notification.type.forum',
		);
		$sql = 'SELECT post_id
			FROM ' . POSTS_TABLE . '
			WHERE poster_id = ' . (int) $user_id . '
			ORDER BY post_id';
		$result = $this->db->sql_query($sql);
		$post_ids = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$post_ids[] = (int) $row['post_id'];
			if (count($post_ids) >= 500)
			{
				$this->notification_manager->delete_notifications($notification_types, $post_ids);
				$post_ids = array();
			}
		}
		$this->db->sql_freeresult($result);
		if ($post_ids)
		{
			$this->notification_manager->delete_notifications($notification_types, $post_ids);
		}

		$sql = 'SELECT topic_id
			FROM ' . TOPICS_TABLE . '
			WHERE topic_poster = ' . (int) $user_id;
		$result = $this->db->sql_query($sql);
		$topic_ids = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$topic_ids[] = (int) $row['topic_id'];
			if (count($topic_ids) >= 500)
			{
				$this->notification_manager->delete_notifications('notification.type.topic', $topic_ids);
				$topic_ids = array();
			}
		}
		$this->db->sql_freeresult($result);
		if ($topic_ids)
		{
			$this->notification_manager->delete_notifications('notification.type.topic', $topic_ids);
		}
	}

	private function invalidate_cache()
	{
		$this->active_users = null;
		$this->topic_authors = null;

		$sql = 'SELECT search_key
			FROM ' . SEARCH_RESULTS_TABLE;
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$this->cache->destroy('_search_results_' . $row['search_key']);
		}
		$this->db->sql_freeresult($result);
	}
}
