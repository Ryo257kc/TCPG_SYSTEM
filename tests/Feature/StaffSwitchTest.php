<?php

namespace Tests\Feature;

use App\Http\Middleware\StaffPortalAuthenticate;
use App\Services\Admin\V2\AdminTwoFactorService;
use App\Services\StaffPortal\StaffSwitchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class StaffSwitchTest extends TestCase
{
    private StaffSwitchService $switch;
    private AdminTwoFactorService $twoFactor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver'=>'array','staff_switch.enabled'=>true]);
        DB::shouldReceive('connection')->never();
        Log::spy();
        $this->twoFactor=Mockery::mock(AdminTwoFactorService::class);
        $this->twoFactor->shouldReceive('enabled')->andReturn(false)->byDefault();
        $this->switch=Mockery::mock(StaffSwitchService::class,[$this->twoFactor])->makePartial();
        $people=[
            'root'=>['staff_id'=>'root','staff_name'=>'システムマスタ','is_admin'=>1,'employment'=>'在職'],
            'user'=>['staff_id'=>'user','staff_name'=>'スタッフ','is_admin'=>0,'employment'=>'在職'],
            'manager'=>['staff_id'=>'manager','staff_name'=>'店舗管理者','is_admin'=>0,'is_store_management_user'=>1,'employment'=>'在職'],
            'retired'=>['staff_id'=>'retired','staff_name'=>'退職者','is_admin'=>0,'employment'=>'退職'],
            'transferred'=>['staff_id'=>'transferred','staff_name'=>'転籍前','is_admin'=>0,'employment'=>'転籍'],
        ];
        $this->switch->shouldReceive('find')->andReturnUsing(fn($id)=>$people[$id]??null)->byDefault();
        $this->app->instance(StaffSwitchService::class,$this->switch);
    }

    private function request(array $values=[]): Request
    {
        $request=Request::create('/staff/switch-staff','POST');
        $session=app('session')->driver();$session->flush();$session->put($values);
        $request->setLaravelSession($session);
        return $request;
    }

    public function test_switch_and_return_preserve_actor_and_rotate_old_form_token(): void
    {
        $r=$this->request(['staff_id'=>'root']);
        $this->switch->establish($r,$this->switch->find('root'));
        $r->session()->regenerateToken();$old=$r->session()->token();
        $this->switch->switchTo($r,'user');
        self::assertSame('root',$r->session()->get('staff_switch_actor'));
        self::assertSame('user',$r->session()->get('staff_id'));
        self::assertNotSame($old,$r->session()->token());
        $this->switch->switchTo($r,'root');
        self::assertSame('root',$r->session()->get('staff_id'));
        Log::shouldHaveReceived('info')->twice();
    }

    public function test_regular_staff_and_store_manager_cannot_establish_switch_permission(): void
    {
        foreach(['user','manager'] as $id){
            $r=$this->request(['staff_id'=>$id,'staff_switch_actor'=>'root']);
            $this->switch->establish($r,$this->switch->find($id));
            self::assertNull($this->switch->actor($r));
            self::assertFalse($r->session()->has('staff_switch_actor'));
        }
    }

    public function test_direct_switch_post_does_not_trust_current_staff_or_request_actor(): void
    {
        $this->withoutMiddleware(StaffPortalAuthenticate::class);
        $this->withSession(['staff_id'=>'root'])->post('/staff/switch-staff',[
            'target_staff_id'=>'user','staff_switch_actor'=>'root',
        ])->assertForbidden();
    }

    public function test_lost_actor_privilege_blocks_switch_even_if_current_target_is_admin(): void
    {
        $this->withoutMiddleware(StaffPortalAuthenticate::class);
        $this->withSession(['staff_id'=>'root','staff_switch_actor'=>'manager'])
            ->post('/staff/switch-staff',['target_staff_id'=>'user'])->assertForbidden();
    }

    public function test_retired_or_nonexistent_target_is_rejected_without_changing_staff(): void
    {
        $this->withoutMiddleware(StaffPortalAuthenticate::class);
        foreach(['retired','transferred','missing'] as $id){
            $this->withSession(['staff_id'=>'root','staff_switch_actor'=>'root'])
                ->post('/staff/switch-staff',['target_staff_id'=>$id])->assertStatus(422)->assertSessionHas('staff_id','root');
        }
    }

    public function test_admin_entry_requires_original_two_factor_after_switch_to_other_staff(): void
    {
        $r=$this->request(['staff_id'=>'user','staff_switch_actor'=>'root','staff_switch_admin_entry'=>true,'admin_logged_in'=>true,'admin_staff_id'=>'root']);
        $this->twoFactor->shouldReceive('enabled')->andReturn(true);
        $this->twoFactor->shouldReceive('verified')->with($r)->andReturn(false);
        self::assertNull($this->switch->actor($r));
    }

    public function test_header_is_hidden_without_actor_and_shows_selection_and_return_with_actor(): void
    {
        $normal=$this->view('staff_portal.shared.app_header',['displayName'=>'スタッフ','staffSwitchContext'=>null]);
        $normal->assertDontSee('target_staff_id',false);
        $switched=$this->view('staff_portal.shared.app_header',['displayName'=>'スタッフ','staffSwitchContext'=>[
            'actor_id'=>'root','target_id'=>'user','options'=>[['id'=>'root','name'=>'システムマスタ'],['id'=>'user','name'=>'スタッフ']],
        ]]);
        $switched->assertSee('target_staff_id',false)->assertSee('自分に戻る')->assertSee('value="user" selected',false);
    }

    public function test_clearing_switch_state_removes_actor_and_admin_entry(): void
    {
        $r=$this->request(['staff_id'=>'user','staff_switch_actor'=>'root','staff_switch_admin_entry'=>true]);
        $this->switch->clear($r);
        self::assertFalse($r->session()->has('staff_switch_actor'));
        self::assertFalse($r->session()->has('staff_switch_admin_entry'));
    }

    public function test_feature_can_be_disabled_without_leaving_switch_permission(): void
    {
        config(['staff_switch.enabled'=>false]);
        $r=$this->request(['staff_id'=>'root','staff_switch_actor'=>'root']);
        self::assertNull($this->switch->actor($r));
        $this->switch->establish($r,$this->switch->find('root'));
        self::assertFalse($r->session()->has('staff_switch_actor'));
    }

    public function test_old_form_token_is_rejected_after_switch_before_any_save(): void
    {
        $r=$this->request(['staff_id'=>'root','staff_switch_actor'=>'root']);
        $r->session()->regenerateToken();$old=$r->session()->token();
        $this->switch->switchTo($r,'user');
        $r->request->set('_token',$old);
        $csrf=new class($this->app,$this->app['encrypter']) extends \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken {
            protected function runningUnitTests() { return false; }
        };
        $this->expectException(\Illuminate\Session\TokenMismatchException::class);
        $csrf->handle($r,function(){self::fail('Old form must not reach a save action.');});
    }

    public function test_staff_middleware_ends_switch_when_original_authentication_is_lost(): void
    {
        $r=$this->request(['staff_id'=>'user','staff_switch_actor'=>'root','staff_switch_admin_entry'=>true]);
        $middleware=new StaffPortalAuthenticate($this->twoFactor);
        $response=$middleware->handle($r,function(){self::fail('Expired switch must not reach staff actions.');});
        self::assertSame(route('login.portal'),$response->getTargetUrl());
        self::assertFalse($r->session()->has('staff_id'));
        self::assertFalse($r->session()->has('staff_switch_actor'));
    }

    private function middleware(): StaffPortalAuthenticate
    {
        // このテストの操作対象はシステムマスタ本人。既存のプロフィールDB読取だけをモックする。
        return new class($this->twoFactor) extends StaffPortalAuthenticate {
            protected function staffPortalStaffRow(string $staffId): ?array
            {
                return ['staff_id'=>$staffId,'is_admin'=>1];
            }
        };
    }

    public function test_options_exclude_transferred_and_retired_accounts_but_keep_parental_leave(): void
    {
        $db=Mockery::mock(\Illuminate\Database\DatabaseManager::class);
        DB::swap($db);
        $connection=Mockery::mock();$query=Mockery::mock();
        $db->shouldReceive('connection')->once()->with('sqlsrv')->andReturn($connection);
        $connection->shouldReceive('table')->once()->with('dbo.mx_staffs')->andReturn($query);
        $query->shouldReceive('orderBy')->once()->with('staff_id')->andReturnSelf();
        $query->shouldReceive('get')->once()->andReturn(collect([
            (object)['staff_id'=>'active','staff_name'=>'在職','employment'=>'在職'],
            (object)['staff_id'=>'old','staff_name'=>'転籍前','employment'=>'転籍'],
            (object)['staff_id'=>'retired','staff_name'=>'退職','employment'=>'退職'],
            (object)['staff_id'=>'leave','staff_name'=>'育休','employment'=>'育児休業中'],
        ]));
        self::assertSame(['active','leave'],array_column($this->switch->options(),'id'));
    }

    public function test_staff_login_does_not_inherit_leftover_admin_two_factor(): void
    {
        $r=$this->request(['staff_id'=>'root','admin_logged_in'=>true,'admin_staff_id'=>'root',
            'admin_2fa_staff_id'=>'root','admin_2fa_version'=>'old-version']);
        $this->switch->establish($r,['staff_id'=>'root','is_admin'=>1,'employment'=>'在職'],false);
        self::assertFalse($r->session()->get('staff_switch_admin_entry'));
        $this->twoFactor->shouldNotReceive('verified');
        $response=$this->middleware()->handle($r,function($r){
            $this->switch->switchTo($r,'user');
            return response('ok');
        });
        self::assertSame(200,$response->getStatusCode());
        self::assertSame('user',$r->session()->get('staff_id'));
    }

    public function test_admin_entry_verifies_once_per_request_and_rechecks_on_next_request(): void
    {
        $root=['staff_id'=>'root','is_admin'=>1,'employment'=>'在職'];
        $this->switch->shouldReceive('find')->with('root')->twice()->andReturn($root);
        $this->twoFactor->shouldReceive('enabled')->andReturn(true);
        $this->twoFactor->shouldReceive('verified')->twice()->andReturn(true);
        $r=$this->request(['staff_id'=>'root','staff_switch_actor'=>'root','staff_switch_admin_entry'=>true,
            'admin_logged_in'=>true,'admin_staff_id'=>'root','admin_2fa_staff_id'=>'root','admin_2fa_version'=>'version']);
        $this->middleware()->handle($r,function($r){
            $this->switch->switchTo($r,'user');
            return response('ok');
        });
        // セッションを共有しても、新しいRequestでは確認結果を使い回さない。
        $next=Request::create('/staff/switch-staff','POST');$next->setLaravelSession($r->session());
        self::assertSame($root,$this->switch->actor($next));
    }
}
