<?php

namespace App\Http\Middleware;

use App\Http\Controllers\StaffPortal\Concerns\HandlesStaffPortalContext;
use App\Services\Admin\V2\AdminTwoFactorService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffPortalAuthenticate
{
    use HandlesStaffPortalContext;

    public function __construct(private readonly AdminTwoFactorService $twoFactor)
    {
    }

    public function handle(Request $request, Closure $next): Response|RedirectResponse
    {
        $staffId = (string) $request->session()->get('staff_id', '');
        if ($staffId === '') {
            return redirect()->route('login.portal')->with('errorMessage', 'ログインしてください。');
        }

        $switch = app(\App\Services\StaffPortal\StaffSwitchService::class);
        \Illuminate\Support\Facades\View::share('staffSwitchContext', null);
        if ($request->session()->has('staff_switch_actor')) {
            $actor = $switch->actor($request);
            if ($actor === null) {
                $switch->clear($request);
                $request->session()->forget('staff_id');
                return redirect()->route('login.portal')->with('errorMessage', 'スタッフ切替の認証が失効しました。ログインし直してください。');
            }
            \Illuminate\Support\Facades\View::share('staffSwitchContext', [
                'actor_id' => trim((string) $actor['staff_id']), 'target_id' => $staffId,
                'options' => $request->isMethod('GET') ? $switch->options() : [],
            ]);
            \Illuminate\Support\Facades\Log::withContext(['actor_staff_id' => $actor['staff_id'], 'target_staff_id' => $staffId]);
        }

        // 切替セッションの認証元は上のactor()で確認済み。管理側由来なら2FAも確認する。
        // 切替導入前の既存の管理者引継ぎセッションには従来の失効確認を維持する。
        if (!$request->session()->has('staff_switch_actor')
            && $this->twoFactor->enabled()
            && $request->session()->get('admin_2fa_staff_id') === $staffId
            && !$this->twoFactor->verified($request)) {
            $this->twoFactor->clear($request);

            return redirect()->route('login.portal')->with('errorMessage', '管理者認証が失効しました。ログインし直してください。');
        }

        $staffRow = $this->staffPortalStaffRow($staffId);
        if (!$this->isAdmin($staffRow) && $this->isMaintenanceWindow()) {
            $request->session()->forget('staff_id');

            return redirect()->route('login.portal')->with('errorMessage', 'ただいまメンテナンス中です。しばらくしてから再度ログインしてください。');
        }

        return $next($request);
    }
}
