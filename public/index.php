<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once CAMPUS_APP . '/models/PostRepository.php';
require_once CAMPUS_APP . '/models/ReportRepository.php';
require_once CAMPUS_APP . '/models/Claim.php';
require_once CAMPUS_APP . '/controllers/AuthController.php';
require_once CAMPUS_APP . '/controllers/InviteAdminController.php';
require_once CAMPUS_APP . '/controllers/PostController.php';
require_once CAMPUS_APP . '/controllers/AdminController.php';
require_once CAMPUS_APP . '/controllers/ClaimController.php';
require_once CAMPUS_APP . '/controllers/HealthController.php';
require_once CAMPUS_APP . '/services/ImageService.php';
require_once CAMPUS_APP . '/controllers/ImageController.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rtrim($path, '/') : '/';
$path = $path === '' ? '/' : $path;

$auth = new AuthController();
$healthController = new HealthController();

function new_post_controller(): PostController
{
    return new PostController(new PostRepository(db()), new ReportRepository(db()));
}

try {
    if ($method === 'GET' && $path === '/') {
        new_post_controller()->index();
        return;
    }

    if ($method === 'GET' && $path === '/health') {
        $healthController->index();
        return;
    }

    if ($method === 'GET' && $path === '/posts/mine') {
        $postController = new PostController(new PostRepository(db()), new ReportRepository(db()));
        $postController->mine();
        return;
    }

    if ($method === 'GET' && $path === '/login') {
        $auth->showLogin();
        return;
    }

    if ($method === 'POST' && $path === '/login') {
        $auth->login();
        return;
    }

    if ($method === 'POST' && $path === '/logout') {
        $auth->logout();
        return;
    }

    if ($method === 'GET' && $path === '/register') {
        $auth->showRegister();
        return;
    }

    if ($method === 'POST' && $path === '/register') {
        $auth->register();
        return;
    }

    if ($method === 'GET' && $path === '/activate') {
        $auth->showActivate();
        return;
    }

    if ($method === 'POST' && $path === '/activate') {
        $auth->activate();
        return;
    }

    if ($method === 'GET' && $path === '/account/contact') {
        $auth->showContact();
        return;
    }

    if ($method === 'POST' && $path === '/account/contact') {
        $auth->updateContact();
        return;
    }

    if ($method === 'GET' && $path === '/account') {
        $auth->showAccount();
        return;
    }

    if ($method === 'GET' && $path === '/admin/invites') {
        $controller = new InviteAdminController();
        $controller->index();
        return;
    }

    if ($method === 'POST' && $path === '/admin/invites') {
        $controller = new InviteAdminController();
        $controller->create();
        return;
    }

    if ($method === 'POST'
        && preg_match('#^/admin/invites/(\d+)/revoke$#', $path, $inviteRevoke)) {
        $controller = new InviteAdminController();
        $controller->revoke((int) $inviteRevoke[1]);
        return;
    }

    if ($method === 'GET' && $path === '/posts/new') {
        new_post_controller()->createForm();
        return;
    }

    if ($method === 'POST' && $path === '/posts/new') {
        new_post_controller()->store();
        return;
    }

    if (preg_match('#^/posts/(\d+)/edit$#', $path, $matches) && $method === 'GET') {
        new_post_controller()->editForm((int) $matches[1]);
        return;
    }

    if (preg_match('#^/posts/(\d+)/edit$#', $path, $matches) && $method === 'POST') {
        new_post_controller()->update((int) $matches[1]);
        return;
    }

    if (preg_match('#^/posts/(\d+)/resolve$#', $path, $matches) && $method === 'POST') {
        new_post_controller()->resolve((int) $matches[1]);
        return;
    }

    if (preg_match('#^/posts/(\d+)/reports$#', $path, $matches) && $method === 'POST') {
        new_post_controller()->submitReport((int) $matches[1]);
        return;
    }

    if ($method === 'GET' && $path === '/admin/reports') {
        $controller = new AdminController(new PostRepository(db()), new ReportRepository(db()));
        $controller->reports();
        return;
    }

    if (preg_match('#^/admin/posts/(\d+)/remove$#', $path, $matches) && $method === 'POST') {
        $controller = new AdminController(new PostRepository(db()), new ReportRepository(db()));
        $controller->removePost((int) $matches[1]);
        return;
    }

    if (preg_match('#^/posts/(\d+)$#', $path, $matches) && $method === 'GET') {
        new_post_controller()->show((int) $matches[1]);
        return;
    }

    $imageDeleteRoute = preg_match('#^/posts/(\d+)/images/(\d+)/delete$#', $path, $imageDelete);
    $postImageRoute = preg_match('#^/posts/(\d+)/image$#', $path, $imagePost);
    $imageRoute = preg_match('#^/images/(\d+)$#', $path, $imageRead);
    if ($imageDeleteRoute || $postImageRoute || $imageRoute) {
        if ($imageDeleteRoute && $method === 'POST') {
            $controller = new ImageController();
            $controller->delete((int) $imageDelete[1], (int) $imageDelete[2]);
            return;
        }
        if ($postImageRoute && $method === 'POST') {
            $controller = new ImageController();
            $controller->upload((int) $imagePost[1]);
            return;
        }
        if ($imageRoute && $method === 'GET') {
            $controller = new ImageController();
            $controller->show((int) $imageRead[1]);
            return;
        }

        $allowed = $imageRoute ? ['GET'] : ['POST'];
        header('Allow: ' . implode(', ', $allowed));
        http_response_code(405);
        render('errors/400', [
            'title' => '请求方法不支持',
            'message' => '请使用页面提供的操作提交或读取图片。',
            'backUrl' => '/',
            'backLabel' => '返回失物大厅',
        ]);
        return;
    }

    $postClaimsRoute = preg_match('#^/posts/(\d+)/claims$#', $path, $postClaim);
    $claimRoute = preg_match(
        '#^/claims/(\d+)(?:/(approve|reject|revoke|contact))?$#',
        $path,
        $claimMatch
    );
    if ($postClaimsRoute || $claimRoute) {
        $controller = new ClaimController(new Claim(db()));
        $action = $claimMatch[2] ?? 'detail';
        $allowed = $postClaimsRoute
            ? ['GET', 'POST']
            : (in_array($action, ['detail', 'contact'], true) ? ['GET'] : ['POST']);
        if (!in_array($method, $allowed, true)) {
            header('Allow: ' . implode(', ', $allowed));
            throw new ClaimProblem('请使用页面提供的操作提交申请或审批。', 405);
        }
        if ($postClaimsRoute) {
            $controller->postClaims((int) $postClaim[1], $method);
        } elseif ($action === 'detail') {
            $controller->detail((int) $claimMatch[1]);
        } elseif ($action === 'contact') {
            $controller->contact((int) $claimMatch[1]);
        } else {
            $controller->decide((int) $claimMatch[1], $action);
        }
        return;
    }

    http_response_code(404);
    render('errors/404', [
        'title' => '页面不存在',
        'message' => '请求的路径不存在。',
        'backUrl' => '/',
        'backLabel' => '返回失物大厅',
    ]);
} catch (ClaimProblem $e) {
    $status = $e->getCode();
    http_response_code($status);
    $view = in_array($status, [403, 404], true) ? 'errors/' . $status : 'errors/400';
    render($view, [
        'title' => '无法完成认领操作',
        'message' => $e->getMessage(),
        'backUrl' => '/',
        'backLabel' => '返回失物大厅',
    ]);
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    render('errors/500', [
        'title' => '处理失败',
        'message' => '服务器处理请求时发生错误，请检查数据库和运行环境。',
        'backUrl' => '/',
        'backLabel' => '返回失物大厅',
    ]);
}
