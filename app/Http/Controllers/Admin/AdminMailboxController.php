<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\CreateMailboxAccountAction;
use App\Actions\Admin\DeleteMailboxAccountAction;
use App\Actions\Admin\DeleteMailboxMessageAction;
use App\Actions\Admin\QueueAdminMailboxEmailAction;
use App\Actions\Admin\UpdateMailboxAccountAction;
use App\Data\Admin\MailboxAccountData;
use App\Data\Admin\SendAdminMailboxEmailData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendAdminMailboxEmailRequest;
use App\Http\Requests\Admin\StoreMailboxAccountRequest;
use App\Http\Requests\Admin\UpdateMailboxAccountRequest;
use App\Http\Requests\Admin\UpsertMailboxSettingsRequest;
use App\Services\Admin\AdminMailboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class AdminMailboxController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly AdminMailboxService $mailbox,
    ) {}

    public function accounts(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request, 'Super admin access required.');

        return response()->json([
            'accounts' => $this->mailbox->listMaskedAccounts(),
        ]);
    }

    public function storeAccount(StoreMailboxAccountRequest $request, CreateMailboxAccountAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');

        return response()->json(
            $action->execute($admin, MailboxAccountData::fromRequest($request)),
            201,
        );
    }

    public function updateAccount(
        UpdateMailboxAccountRequest $request,
        string $accountId,
        UpdateMailboxAccountAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');

        try {
            return response()->json($action->execute($admin, $accountId, MailboxAccountData::fromRequest($request)));
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function destroyAccount(Request $request, string $accountId, DeleteMailboxAccountAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');

        try {
            return response()->json([
                'accounts' => $action->execute($admin, $accountId, $request->ip()),
            ]);
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function settings(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request, 'Super admin access required.');
        $account = $this->mailbox->resolveAccount(
            is_string($request->query('account_id')) ? $request->query('account_id') : null
        );

        return response()->json([
            'settings' => $this->mailbox->maskAccount($account ?? []),
        ]);
    }

    public function updateSettings(
        UpsertMailboxSettingsRequest $request,
        UpdateMailboxAccountAction $updateAction,
        CreateMailboxAccountAction $createAction,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');
        $account = $this->mailbox->resolveAccount(
            is_string($request->input('account_id')) ? $request->input('account_id') : null
        );
        $data = MailboxAccountData::fromRequest($request);

        $result = $account !== null && ! empty($account['id'])
            ? $updateAction->execute($admin, (string) $account['id'], $data)
            : $createAction->execute($admin, $data);

        return response()->json(['settings' => $result['account'] ?? $result], 200);
    }

    public function testConnection(Request $request, ?string $accountId = null): JsonResponse
    {
        $this->assertSuperAdmin($request, 'Super admin access required.');
        $resolvedId = $accountId ?? (is_string($request->input('account_id')) ? $request->input('account_id') : null);
        $config = $this->mailbox->resolveAccount($resolvedId);

        if ($config === null || ! $this->mailbox->isConfigured($config)) {
            return response()->json([
                'message' => 'Please save your IMAP and SMTP credentials before testing.',
            ], 422);
        }

        try {
            return response()->json($this->mailbox->testConnection($config));
        } catch (Throwable $e) {
            return response()->json(['message' => 'IMAP test failed: '.$e->getMessage()], 422);
        }
    }

    public function messages(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request, 'Super admin access required.');
        $config = $this->mailbox->resolveAccount(
            is_string($request->query('account_id')) ? $request->query('account_id') : null
        );

        if ($config === null || ! $this->mailbox->isConfigured($config)) {
            return response()->json([
                'configured' => false,
                'folder' => 'INBOX',
                'folders' => ['INBOX'],
                'messages' => [],
                'total' => 0,
            ]);
        }

        $folder = trim((string) $request->query('folder', 'INBOX')) ?: 'INBOX';

        try {
            return response()->json($this->mailbox->fetchMessages(
                $config,
                $folder,
                max(1, (int) $request->integer('page', 1)),
                min(50, max(1, (int) $request->integer('limit', 25))),
                trim((string) $request->query('search', '')),
            ));
        } catch (Throwable $e) {
            return response()->json(['message' => 'Unable to read mailbox: '.$e->getMessage()], 502);
        }
    }

    public function showMessage(Request $request, int $uid): JsonResponse
    {
        $this->assertSuperAdmin($request, 'Super admin access required.');
        $config = $this->mailbox->resolveAccount(
            is_string($request->query('account_id')) ? $request->query('account_id') : null
        );

        if ($config === null || ! $this->mailbox->isConfigured($config)) {
            return response()->json(['message' => 'Company mailbox is not configured.'], 422);
        }

        $folder = trim((string) $request->query('folder', 'INBOX')) ?: 'INBOX';

        try {
            $msg = $this->mailbox->fetchMessage($config, $folder, $uid);
            if ($msg === null) {
                return response()->json(['message' => 'Email message not found.'], 404);
            }

            return response()->json(['message' => $msg]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Unable to load email message: '.$e->getMessage()], 502);
        }
    }

    public function deleteMessage(Request $request, int $uid, DeleteMailboxMessageAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');
        $config = $this->mailbox->resolveAccount(
            is_string($request->query('account_id')) ? $request->query('account_id') : null
        );

        if ($config === null || ! $this->mailbox->isConfigured($config)) {
            return response()->json(['message' => 'Company mailbox is not configured.'], 422);
        }

        $folder = trim((string) $request->query('folder', 'INBOX')) ?: 'INBOX';

        try {
            $action->execute($admin, $config, $folder, $uid, $request->ip());

            return response()->json(['deleted' => true]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Unable to delete email message: '.$e->getMessage()], 502);
        }
    }

    public function send(SendAdminMailboxEmailRequest $request, QueueAdminMailboxEmailAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request, 'Super admin access required.');
        $data = SendAdminMailboxEmailData::fromRequest($request);
        $config = $this->mailbox->resolveAccount($data->accountId);

        if ($config === null || ! $this->mailbox->isConfigured($config)) {
            return response()->json(['message' => 'Please configure company mailbox settings first.'], 422);
        }

        $action->execute($admin, $config, $data);

        return response()->json(['sent' => true, 'queued' => true], 202);
    }
}
