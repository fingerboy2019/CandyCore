<?php
/***
 * Candy框架 OAuth2/SSO 初始化命令
 *
 * 发布 Source/Inc/Sso.inc.php、建 SSO 数据表、注册默认客户端。
 * 框架本体不带登录表单：授权页与账号校验由项目侧实现（ssoService 钩子）。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-29 $
 */

declare(strict_types=1);

namespace Console\Command\Sso;

use Candy\Extend\OAuth\Installer;
use Console\Command;
use Console\Input;
use Console\Input\Option;
use Console\Output;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

class Init extends Command
{
	/**
	 * 配置指令
	 *
	 * @return void
	 */
	protected function configure(): void
	{
		$this->setName('sso:init')
			->addOption('force', 'f', Option::VALUE_NONE, 'Overwrite Source/Inc/Sso.inc.php')
			->addOption('callback', 'c', Option::VALUE_REQUIRED, 'Default client redirect uri', Installer::DEFAULT_CALLBACK)
			->setDescription('Init SSO: publish Source/Inc/Sso.inc.php, create tables, register default client');
	}

	/**
	 * 执行
	 *
	 * @param Input $input 输入
	 * @param Output $output 输出
	 * @return void
	 */
	protected function execute(Input $input, Output $output): void
	{
		$force = (bool)$input->getOption('force');
		$callback = (string)($input->getOption('callback') ?: Installer::DEFAULT_CALLBACK);
		$result = Installer::install($force, $callback);

		$ok = (int)($result['code'] ?? 1) === 0;
		$output->writeln(($ok ? '<info>' : '<error>') . ($result['message'] ?? 'sso:init failed') . ($ok ? '</info>' : '</error>'));

		foreach (($result['data']['steps'] ?? []) as $name => $step) {
			if (!is_array($step)) {
				continue;
			}
			$flag = !empty($step['skipped']) ? 'skip' : 'ok';
			$output->writeln('  <comment>[' . $flag . ']</comment> ' . $name . ': ' . ($step['message'] ?? ''));
		}
		if (!empty($result['data']['config'])) {
			$output->writeln('<comment>Config: ' . $result['data']['config'] . '</comment>');
		}
		if (!empty($result['data']['hint'])) {
			$output->writeln('<comment>' . $result['data']['hint'] . '</comment>');
		}
	}
}
