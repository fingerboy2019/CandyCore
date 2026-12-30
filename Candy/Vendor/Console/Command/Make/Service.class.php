<?php
/***
 * Candy 框架 make:service
 *
 * 在 Application/{App}/Services/ 下生成业务服务类；
 * 命名空间 APP\Service\{App}，由应用内控制器/模型按需 new 或注入。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-30 10:40:00 $
 */

declare(strict_types=1);

namespace Console\Command\Make;

use Console\{Command, Input, Output};
use Console\Input\Argument;

class Service extends Command
{
	protected $type = 'Service';

	protected function configure(): void
	{
		parent::configure();
		$this->setName('make:service')
			->addArgument('appName', Argument::OPTIONAL, 'The name of the app')
			->addArgument('serviceName', Argument::OPTIONAL, 'The name of the service')
			->setDescription('Create a Service class under Application/{App}/Services.');
	}

	protected function execute(Input $input, Output $output)
	{
		$appName = ucfirst(trim($input->getArgument('appName') ?? ''));
		$serviceName = ucfirst(trim($input->getArgument('serviceName') ?? ''));

		if ($serviceName === '') {
			$serviceName = $appName;
			$appName = 'Home';
		}

		$className = $serviceName;
		$pathname = $this->getPathName($appName, $className);

		if (is_file($pathname)) {
			$output->writeln('<error>' . $this->type . ':' . $className . ' already exists!</error>');
			return false;
		}

		if (!is_dir(dirname($pathname))) {
			mkdir(dirname($pathname), 0755, true);
		}

		file_put_contents($pathname, $this->buildClass($appName, $className));

		$output->writeln('<info>' . $this->type . ':' . $className . ' created successfully.</info>');
		return true;
	}

	/**
	 * 生成服务类源码
	 *
	 * 约定：只承载业务逻辑，不直接输出响应；
	 * 分支一律 if {} else {}，不写 return; 提前退出。
	 *
	 * @param string $app 应用名
	 * @param string $className 类名
	 * @return string
	 */
	protected function buildClass(string $app, string $className): string
	{
		$date = date('Y-m-d H:i:s');
		return <<<PHP
<?php
/***
 * {$className} 业务服务
 *
 * 业务说明：只做业务处理，不直接输出响应；由控制器或模型调用。
 *
 * \$Author: 刘森 (fingerboy@qq.com) \$
 * \$Date: {$date} \$
 *
 * @package APP\Service\\{$app}
 */

declare(strict_types=1);

namespace APP\Service\\{$app};

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

class {$className}
{
	/**
	 * 业务入口
	 *
	 * @param array \$data 入参
	 * @return array
	 */
	public function handle(array \$data): array
	{
		if (empty(\$data)) {
			return ['ok' => false, 'message' => '参数为空'];
		} else {
			// TODO: 业务处理
			return ['ok' => true, 'data' => \$data];
		}
	}
}

PHP;
	}

	/**
	 * @param string $appName 应用
	 * @param string $className 类名
	 * @return string
	 */
	protected function getPathName(string $appName, string $className): string
	{
		return C('CANDYROOT') . 'Application/' . $appName . '/Services/' . $className . '.class.php';
	}
}
