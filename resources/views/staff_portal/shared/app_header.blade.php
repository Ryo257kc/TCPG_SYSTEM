@if (!empty($staffSwitchContext))
        <form class="staff-switch-toolbar" method="post" action="{{ route('staff_portal.switch_staff') }}">
            @csrf
            <label>スタッフ切替
                <select name="target_staff_id" onchange="this.form.requestSubmit()">
                    @foreach ($staffSwitchContext['options'] as $option)
                    <option value="{{ $option['id'] }}" @selected($staffSwitchContext['target_id'] === $option['id'])>{{ $option['id'] }} {{ $option['name'] }}{{ $staffSwitchContext['actor_id'] === $option['id'] ? '（自分）' : '' }}</option>
                    @endforeach
                </select>
            </label>
            @if ($staffSwitchContext['actor_id'] !== $staffSwitchContext['target_id'])
            <button type="button" onclick="this.form.elements.target_staff_id.value = @js($staffSwitchContext['actor_id']); this.form.requestSubmit();">自分に戻る</button>
            @endif
        </form>
@endif
<section class="panel app-header-panel">
    <div class="header-row">
        <h1>TCPG SYSTEM</h1>
        <p class="welcome-name">
            @if (($showWelcomePrefix ?? true))
                ようこそ、
            @endif
            {{ $displayName }} さん
        </p>
        <nav class="quick-menu" aria-label="header-menu">
            <a class="quick-link" href="{{ route('dashboard') }}">TOP</a>
            <a class="quick-link" href="{{ route('attendance.monthly') }}">{{ $attendanceLabel ?? '月間勤怠' }}</a>
            <a class="quick-link" href="{{ route('mypage') }}">MyPage</a>
        </nav>
        <a class="quick-link logout" href="{{ route('login.portal') }}">ログアウト</a>
    </div>
</section>
