<?php

define('ANONYMOUS', 1);
define('ITEM_APPROVED', 1);
define('ITEM_UNAPPROVED', 0);
define('ITEM_REAPPROVE', 3);
define('ITEM_DELETED', 2);
define('POSTS_TABLE', 'phpbb_posts');
define('TOPICS_TABLE', 'phpbb_topics');
define('USERS_TABLE', 'phpbb_users');
define('FORUMS_TABLE', 'phpbb_forums');

require __DIR__ . '/../ext/robmcgrath/shadowban/service/shadowban_service.php';

class shadowban_test_db
{
	public $last_sql = '';
	public $rows = array();

	public function sql_in_set($field, $values, $not = false, $allow_empty = false)
	{
		$values = array_map('intval', $values);
		if (!$values)
		{
			return $not ? '1=1' : '1=0';
		}

		return $field . ($not ? ' NOT IN (' : ' IN (') . implode(', ', $values) . ')';
	}

	public function sql_query($sql)
	{
		$this->last_sql = $sql;

		return 1;
	}

	public function sql_query_limit($sql, $limit)
	{
		return $this->sql_query($sql);
	}

	public function sql_fetchrow($result)
	{
		return array_shift($this->rows) ?: false;
	}

	public function sql_freeresult($result)
	{
	}
}

class shadowban_test_auth
{
	public $permissions = array();

	public function acl_get($permission)
	{
		return !empty($this->permissions[$permission]);
	}
}

class shadowban_test_user
{
	public $data;

	public function __construct($user_id)
	{
		$this->data = array('user_id' => $user_id);
	}
}

class shadowban_test_cache
{
}

function expect($condition, $message)
{
	if (!$condition)
	{
		fwrite(STDERR, $message . "\n");
		exit(1);
	}
}

$db = new shadowban_test_db();
$auth = new shadowban_test_auth();
$user = new shadowban_test_user(42);
$service = new \robmcgrath\shadowban\service\shadowban_service(
	$db,
	$auth,
	$user,
	new shadowban_test_cache(),
	new stdClass(),
	'phpbb_'
);

$predicate = $service->visibility_predicate('post', 'p.');
expect(strpos($predicate, 'p.poster_id = 42') !== false, 'A user must retain visibility of their own posts.');
expect(strpos($predicate, 'NOT EXISTS') !== false, 'Ordinary users must exclude active shadowbanned authors.');
expect(strpos($predicate, 'hidden_topic.topic_id = p.topic_id') !== false, 'Ordinary users must exclude replies inside shadowbanned users’ topics.');
$unaliased_predicate = $service->visibility_predicate('post', '');
expect(strpos($unaliased_predicate, 'hidden_topic.topic_id = phpbb_posts.topic_id') !== false, 'Unaliased core post queries must qualify their outer topic id.');

$topic_predicate = $service->visibility_predicate('topic', 't.');
expect(strpos($topic_predicate, 't.topic_poster = 42') !== false, 'Topic visibility must use the topic starter field.');

$auth->permissions['m_shadowban_view'] = true;
expect($service->visibility_predicate('post', 'p.') === '', 'Authorized staff must not receive the shadowban SQL filter.');

$auth->permissions = array();
$global_sql = $service->global_visibility_sql('post', 'p.', array(4), array(8));
expect(strpos($global_sql, 'p.forum_id NOT IN (4)') !== false, 'Global visibility must preserve excluded-forum handling.');
expect(strpos($global_sql, 'p.forum_id IN (8)') !== false, 'Global visibility must preserve moderator-forum handling.');
expect(strpos($global_sql, 'p.poster_id = 42') !== false, 'Global visibility must preserve author-owned post visibility.');

$db->rows = array();
$service->get_latest_visible_post(0, array(5));
expect(strpos($db->last_sql, 'hidden_topic.topic_id = p.topic_id') !== false, 'Forum last-post lookup must exclude replies in a shadowbanned starter’s topic.');
expect(strpos($db->last_sql, 'own_topic.topic_poster = 42') !== false, 'The topic author must retain their own topic’s last-post metadata.');

$db->rows = array(array('post_count' => 4, 'topic_count' => 2));
$service->get_visible_forum_counts(array(5));
expect(strpos($db->last_sql, 'hidden_topic.topic_id = p.topic_id') !== false, 'Forum post totals must exclude replies inside shadowbanned topics.');
expect(strpos($db->last_sql, 't.topic_poster = 42') !== false, 'Forum topic totals must preserve a shadowbanned user’s own view.');

$db->rows = array();
$service->get_visible_topic_counts(array(20));
expect(strpos($db->last_sql, 'hidden_topic.topic_id = p.topic_id') !== false, 'Topic post counters must exclude replies inside shadowbanned topics.');

echo "Visibility predicate tests passed.\n";
