<?php
/***
 * Candy框架 Controller类
 *
 * 生成的骨架遵守项目约定：
 *   ① 语言包落到 Languages/{当前语言}/ 且带 return $LANG;
 *   ② 分支一律 if {} else {}，不生成 return; 提前退出
 *   ③ 跳转地址统一 U()，不出现硬编码路由路径
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2022-3-5 17:20:22 $
 */

declare(strict_types=1);
namespace Console\Command\Make;

use \Console\{Command,Input,Output};
use \Console\Input\Argument;

class Controller extends Command
{

    protected $type = "Controller";

    protected function configure(): void
    {
        parent::configure();
        $this->setName('make:controller')
			->addArgument('appName', Argument::OPTIONAL, "The name of the app")
			->addArgument('controllerName', Argument::OPTIONAL, "The name of the Controller")
            ->setDescription('Create a new resource controller class.');
    }

	protected function execute(Input $input, Output $output)
    {
		$appName = ucfirst(trim($input->getArgument('appName') ?? ''));
		$controllerName = ucfirst(trim($input->getArgument('controllerName') ?? ''));

		if(empty($controllerName)){
			$controllerName = $appName;
			$appName = 'Home';
		}

		$classname = $this->getClassName($appName, $controllerName);
		$pathname = $this->getPathName($classname);

		if (is_file($pathname)) {
            $output->writeln('<error>' . $this->type . ':' . $classname . ' already exists!</error>');
            return false;
        }

		if (!is_dir(dirname($pathname))) {
            mkdir(dirname($pathname), 0755, true);
        }

		//创建操作
		file_put_contents($pathname, $this->buildClass($classname));

		//同步创建语言库：落到当前语言目录，缺 return $LANG; 会直接 500
		$langPath = dirname(dirname($pathname)) . '/Languages/' . $this->langDir() . '/' . $controllerName . '.lang.php';
		if (!is_dir(dirname($langPath))) {
			mkdir(dirname($langPath), 0755, true);
		}
		if (!is_file($langPath)) {
			file_put_contents($langPath, $this->buildLang($controllerName));
		}

		$output->writeln('<info>' . $this->type . ':' . $classname . ' created successfully.</info>');
		$output->writeln('<info>Language:' . $langPath . ' created successfully.</info>');
	}

	protected function buildClass(string $name): string
    {
        $namespace = trim(implode('\\', array_slice(explode('\\', $name), 0, -1)), '\\');
        $class = str_replace($namespace . '\\', '', $name);
        return str_replace(['{%className%}', '{%namespace%}'], [$class,$namespace,], $this->controllerTemplate());
    }

	/**
	 * 控制器模板
	 *
	 * 骨架示例只演示约定写法：整页渲染、表单提交走 if {} else {}、
	 * 跳转用 U() 而不是手写路径。
	 *
	 * @return string
	 */
	protected function controllerTemplate(): string
	{
		return <<<'PHP'
<?php
namespace {%namespace%};

use Candy\APP\Common\Base;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

class {%className%} extends Base
{
    /** 列表页 */
    function index()
    {
        $this->assign('lang', C('LANGINFO'));
        $this->display();
    }

    /**
     * 表单提交
     *
     * 分支统一 if {} else {}：不用 return; 提前退出。
     */
    function save()
    {
        $post = I('post.');

        if ($this->validate($post)) {
            // TODO: 业务处理
            $this->success(L('success'), 1, U('{%className%}/index'));
        } else {
            $this->error(L('error'), 3, U('{%className%}/index'));
        }
    }

    /**
     * 表单校验
     *
     * @param array $post 提交数据
     * @return bool
     */
    private function validate(array $post): bool
    {
        return true;
    }
}

PHP;
	}

	/**
	 * 语言库模板
	 *
	 * 必须 return $LANG;，否则框架 $LANG += include 会抛
	 * Unsupported operand types: array + int。
	 *
	 * @param string $name 控制器名
	 * @return string
	 */
	protected function buildLang(string $name): string
	{
		return str_replace('{%name%}', $name, <<<'PHP'
<?php
/***
 * {%name%} 操作语言库
 */
defined('CANDY') OR die('You Are A Bad Guy. o_O???');

$LANG['success'] = '操作成功';
$LANG['error']   = '操作失败';

return $LANG;

PHP);
	}

	/**
	 * 当前语言目录名
	 *
	 * 取框架 LANG 配置；未配置时回退 zh-cn（项目实际使用的目录）。
	 *
	 * @return string
	 */
	protected function langDir(): string
	{
		// 框架按 G('LANG') 拼 Languages/{lang}/，CLI 下拿不到请求语言时回退 zh-cn
		$lang = function_exists('G') ? trim((string)G('LANG')) : '';
		return $lang === '' ? 'zh-cn' : $lang;
	}

	protected function getClassName(string $app, string $control): string
    {
        return 'APP\\Control\\'. $app . '\\' . $control;
    }

	protected function getPathName(string $name): string
    {
		// 命名空间用 \ 分隔，路径必须按 / 拼接
		$paths = explode('\\', $name);
		$control = array_pop($paths);
		$app = array_pop($paths);
		// APP\Control\Admin\Demo → Application/Admin/Controls/Demo.class.php
		return C('CANDYROOT') . 'Application/' . $app . '/Controls/' . $control . '.class.php';
    }
}
