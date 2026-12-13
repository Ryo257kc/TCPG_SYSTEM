<?php

namespace App\Services\StaffPortal;

use App\Services\Admin\V2\AdminTwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** スタッフ切替の元ログイン者と操作対象を分離する。DBへの書込みは行わない。 */
class StaffSwitchService
{
    public function __construct(private readonly AdminTwoFactorService $twoFactor) {}

    public function establish(Request $request, array $staff, bool $adminEntry = false): void
    {
        $this->clear($request);
        if (!config('staff_switch.enabled')) return;
        if ((int) ($staff['is_admin'] ?? 0) === 1 && !$this->isInactive((string) ($staff['employment'] ?? ''))) {
            $request->session()->put('staff_switch_actor', trim((string) $staff['staff_id']));
            // 入口を明示する。別タブ等に残った管理者認証からスタッフログインの由来を推測しない。
            $request->session()->put('staff_switch_admin_entry', $adminEntry);
        }
    }

    public function clear(Request $request): void
    {
        $request->attributes->remove('_staff_switch_actor_checked');
        $request->session()->forget(['staff_switch_actor', 'staff_switch_admin_entry']);
    }

    public function find(string $id): ?array
    {
        $row = DB::connection('sqlsrv')->table('dbo.mx_staffs')
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$id])
            ->first(['staff_id', 'staff_name', 'is_admin', 'employment']);
        return $row === null ? null : (array) $row;
    }

    public function actor(Request $request): ?array
    {
        if (!config('staff_switch.enabled')) return null;
        $id = (string) $request->session()->get('staff_switch_actor', '');
        if ($id === '') return null;
        // 保存先はRequestだけ。同一POSTのミドルウェアと切替処理で確認を重複させず、
        // 次のHTTPリクエストではDBから元の権限・必要な2FA認証世代を確認し直す。
        $identity = [$id, (bool) $request->session()->get('staff_switch_admin_entry'),
            $request->session()->get('admin_logged_in'), $request->session()->get('admin_staff_id'),
            $request->session()->get('admin_2fa_staff_id'), $request->session()->get('admin_2fa_version')];
        $checked = $request->attributes->get('_staff_switch_actor_checked');
        if (is_array($checked) && $checked['identity'] === $identity) return $checked['staff'];
        if ($request->session()->get('staff_switch_admin_entry')) {
            if (!$request->session()->get('admin_logged_in') || $request->session()->get('admin_staff_id') !== $id
                || ($this->twoFactor->enabled() && !$this->twoFactor->verified($request))) return null;
        }
        $staff = $this->find($id);
        if ($staff === null || (int) $staff['is_admin'] !== 1 || $this->isInactive((string) $staff['employment'])) return null;
        $request->attributes->set('_staff_switch_actor_checked', ['identity' => $identity, 'staff' => $staff]);
        return $staff;
    }

    public function options(): array
    {
        return DB::connection('sqlsrv')->table('dbo.mx_staffs')->orderBy('staff_id')
            ->get(['staff_id', 'staff_name', 'employment'])
            ->filter(fn($row) => !$this->isInactive((string) $row->employment))
            ->map(fn($row) => ['id' => trim((string) $row->staff_id), 'name' => (string) $row->staff_name])
            ->values()->all();
    }

    public function switchTo(Request $request, string $id): void
    {
        $actor = $this->actor($request);
        abort_unless($actor !== null, 403, 'スタッフ切替はシステムマスタのみ利用できます。');
        $target = $this->find($id);
        abort_unless($target !== null && !$this->isInactive((string) $target['employment']), 422, '切替対象のスタッフが見つからないか、退職・転籍済みです。');
        $previous = (string) $request->session()->get('staff_id', '');
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        $request->session()->put('staff_id', trim((string) $target['staff_id']));
        Log::info('スタッフ画面切替', ['actor_id' => $actor['staff_id'], 'from_staff_id' => $previous, 'target_staff_id' => $target['staff_id']]);
    }

    private function isInactive(string $employment): bool
    {
        return str_contains($employment, '退職') || str_contains($employment, '転籍');
    }
}
