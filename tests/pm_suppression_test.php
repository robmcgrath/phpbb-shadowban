<?php

namespace Symfony\Component\EventDispatcher
{
	interface EventSubscriberInterface
	{
	}
}

namespace
{
	require __DIR__ . '/../ext/robmcgrath/shadowban/event/listener.php';

	class shadowban_pm_test_service
	{
		public function is_shadowbanned($user_id)
		{
			return (int) $user_id === 42;
		}
	}

	class shadowban_pm_test_user
	{
		public $data = array('user_id' => 42);
	}

	function pm_expect($condition, $message)
	{
		if (!$condition)
		{
			fwrite(STDERR, $message . "\n");
			exit(1);
		}
	}

	$listener = new \robmcgrath\shadowban\event\listener(
		new shadowban_pm_test_service(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new shadowban_pm_test_user()
	);

	$event = new \ArrayObject(array(
		'mode' => 'post',
		'data' => array(
			'from_user_id' => 42,
			'address_list' => array(
				'u' => array(7 => 'to', 8 => 'bcc'),
				'g' => array(3 => 'to'),
			),
		),
	));
	$listener->suppress_pm_delivery($event);
	pm_expect(
		$event['data']['address_list'] === array('u' => array(42 => 'to'), 'g' => array()),
		'The PM must route only to the sender: ' . var_export($event['data']['address_list'], true)
	);
	pm_expect($event['data']['_shadowban_original_to'] === 'u_7:g_3', 'Original To addresses must be retained for display.');
	pm_expect($event['data']['_shadowban_original_bcc'] === 'u_8', 'Original BCC addresses must be retained for display.');

	$edit_event = new \ArrayObject(array(
		'mode' => 'edit',
		'data' => array(
			'from_user_id' => 42,
			'msg_id' => 101,
			'address_list' => array('u' => array(7 => 'to'), 'g' => array()),
		),
	));
	$listener->suppress_pm_delivery($edit_event);
	pm_expect($edit_event['mode'] === 'post', 'Editing a PM must save as a new sender-only message.');
	pm_expect($edit_event['data']['msg_id'] === 0, 'A suppressed PM edit must not update a recipient-visible message.');

	$normal_event = new \ArrayObject(array(
		'mode' => 'post',
		'data' => array('from_user_id' => 7, 'address_list' => array('u' => array(8 => 'to'))),
	));
	$listener->suppress_pm_delivery($normal_event);
	pm_expect($normal_event['data']['address_list']['u'] === array(8 => 'to'), 'Normal users must retain their PM recipients.');

	echo "PM suppression tests passed.\n";
}
