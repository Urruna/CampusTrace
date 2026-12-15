<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/AccountService.php';

final class InviteAdminController
{
    private function accounts(): AccountService
    {
        return new AccountService(db());
    }

    public function index(): void
    {
        $user = require_admin();
        $createdInvite = $_SESSION['_created_invite'] ?? null;
        unset($_SESSION['_created_invite']);

        $this->renderPage($user, is_array($createdInvite) ? $createdInvite : null);
    }

    public function create(): void
    {
        $user = require_admin();
        verify_csrf();
        $targetUserId = (int) (request_string($_POST, 'user_id') ?? '0');
        $validDays = (int) (request_string($_POST, 'valid_days') ?? '0');

        try {
            $createdInvite = $this->accounts()->createInvite(
                (int) $user['id'],
                $targetUserId,
                $validDays
            );
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $this->renderPage($user, null, $e->getMessage());
            return;
        } catch (Throwable $e) {
            error_log((string) $e);
            http_response_code(500);
            render('errors/500', [
                'title' => '邀请码生成失败',
                'message' => '服务器无法生成邀请码，请稍后再试。',
                'backUrl' => '/admin/invites',
                'backLabel' => '返回邀请码管理',
            ]);
            return;
        }

        $_SESSION['_created_invite'] = $createdInvite;
        set_flash('success', '邀请码已生成。明文只显示一次，请妥善转交。');
        redirect('/admin/invites');
    }

    public function revoke(int $inviteId): void
    {
        $user = require_admin();
        verify_csrf();

        try {
            $this->accounts()->revokeInvite($inviteId, (int) $user['id']);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $this->renderPage($user, null, $e->getMessage());
            return;
        } catch (Throwable $e) {
            error_log((string) $e);
            http_response_code(500);
            render('errors/500', [
                'title' => '撤销邀请码失败',
                'message' => '服务器无法撤销邀请码，请稍后再试。',
                'backUrl' => '/admin/invites',
                'backLabel' => '返回邀请码管理',
            ]);
            return;
        }

        set_flash('success', '邀请码已撤销。');
        redirect('/admin/invites');
    }

    private function renderPage(array $user, ?array $createdInvite, ?string $error = null): void
    {
        render('admin/invites', [
            'title' => '邀请码管理',
            'user' => $user,
            'pendingUsers' => $this->accounts()->listPendingUsers(),
            'invites' => $this->accounts()->listInvites(),
            'createdInvite' => $createdInvite,
            'error' => $error,
            'backUrl' => '/account',
            'backLabel' => '返回个人主页',
        ]);
    }
}
