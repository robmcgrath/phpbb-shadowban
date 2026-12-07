<?php

namespace robmcgrath\shadowban\controller;

class manage
{
	private $user;
	private $request;
	private $template;
	private $helper;
	private $language;
	private $shadowban;

	public function __construct($user, $request, $template, $helper, $language, $shadowban)
	{
		$this->user = $user;
		$this->request = $request;
		$this->template = $template;
		$this->helper = $helper;
		$this->language = $language;
		$this->shadowban = $shadowban;
	}

	public function manage($user_id)
	{
		if (!$this->shadowban->can_manage())
		{
			throw new \phpbb\exception\http_exception(403, 'NO_AUTH_ADMIN');
		}

		$this->language->add_lang('common', 'robmcgrath/shadowban');
		$user_id = (int) $user_id;
		$target = $this->shadowban->get_user($user_id);
		if (!$target || $user_id === ANONYMOUS)
		{
			throw new \phpbb\exception\http_exception(404, 'NO_USER');
		}

		$form_key = 'shadowban_manage_' . $user_id;
		add_form_key($form_key);
		$notice = '';
		if ($this->request->is_set_post('shadowban_action'))
		{
			if (!check_form_key($form_key))
			{
				throw new \phpbb\exception\http_exception(400, 'FORM_INVALID');
			}

			$action = $this->request->variable('shadowban_action', '');
			$reason = trim($this->request->variable('reason', '', true));
			if (function_exists('utf8_substr'))
			{
				$reason = utf8_substr($reason, 0, 1000);
			}

			$moderator_id = (int) $this->user->data['user_id'];
			if ($action === 'ban')
			{
				$changed = $this->shadowban->shadowban($user_id, $moderator_id, $reason);
				$notice = $this->language->lang($changed ? 'SHADOWBAN_APPLIED' : 'SHADOWBAN_ALREADY_ACTIVE');
			}
			else if ($action === 'unban')
			{
				$changed = $this->shadowban->unshadowban($user_id, $moderator_id, $reason);
				$notice = $this->language->lang($changed ? 'SHADOWBAN_REMOVED' : 'SHADOWBAN_NOT_ACTIVE');
			}
			else
			{
				throw new \phpbb\exception\http_exception(400, 'FORM_INVALID');
			}
		}

		$state = $this->shadowban->get_state($user_id);
		$this->template->assign_vars(array(
			'SHADOWBAN_TARGET' => $target['username'],
			'SHADOWBAN_ACTIVE' => (bool) $state['is_active'],
			'SHADOWBAN_REASON' => $state['reason'],
			'SHADOWBAN_APPLIED' => $state['ban_time'] ? $this->user->format_date($state['ban_time']) : '',
			'SHADOWBAN_NOTICE' => $notice,
		));

		foreach ($this->shadowban->get_history($user_id) as $row)
		{
			$this->template->assign_block_vars('history', array(
				'ACTION' => $this->language->lang($row['action'] === 'ban' ? 'SHADOWBAN_HISTORY_BAN' : 'SHADOWBAN_HISTORY_UNBAN'),
				'TIME' => $this->user->format_date($row['action_time']),
				'MODERATOR' => $row['username'] ?: $this->language->lang('SHADOWBAN_UNKNOWN_MODERATOR'),
				'REASON' => $row['reason'],
			));
		}

		return $this->helper->render('@robmcgrath_shadowban/shadowban_manage.html', 'SHADOWBAN_MANAGE_TITLE');
	}
}
