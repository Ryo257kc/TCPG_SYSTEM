<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\AccountingV2Controller;
use App\Services\Admin\V2\Sales\SalesV2Service;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SakuraRewardPeriodTest extends TestCase
{
    public static function months(): array
    {
        return [[7, '2026/8月給与', '2026/7月%賞与'], [8, '2026/9月給与', '2026/8月%賞与']];
    }

    #[DataProvider('months')]
    public function test_salary_uses_next_month_and_bonus_uses_current_month_without_writes(int $month, string $salary, string $bonus): void
    {
        $sales = Mockery::mock(SalesV2Service::class);
        $sales->shouldReceive('summary')->once()->with(sprintf('2026-%02d', $month), '2')->andReturn(['rows' => []]);
        $connection = Mockery::mock(ConnectionInterface::class);
        $query = Mockery::mock(Builder::class);
        DB::shouldReceive('connection')->times(3)->with('sqlsrv')->andReturn($connection);
        $connection->shouldReceive('table')->times(3)->with('dbo.mx_journal_entries as entry')->andReturn($query);
        $query->shouldReceive('leftJoin')->times(3)->andReturnSelf();
        $query->shouldReceive('select')->times(3)->andReturnSelf();
        $query->shouldReceive('where')->with(Mockery::type('Closure'))->andReturnUsing(function ($callback) use ($query) { $callback($query); return $query; });
        $query->shouldReceive('orWhere')->with(Mockery::type('Closure'))->andReturnUsing(function ($callback) use ($query) { $callback($query); return $query; });
        $query->shouldReceive('whereNull')->andReturnSelf();
        $query->shouldReceive('orWhereRaw')->andReturnSelf();
        $query->shouldReceive('orWhere')->with('entry.is_reward_excluded', 0)->andReturnSelf();
        $query->shouldReceive('where')->once()->with('entry.management_number', 'not like', '%月給与%')->andReturnSelf();
        $query->shouldReceive('where')->once()->with('entry.management_number', 'not like', '%月%賞与%')->andReturnSelf();
        $query->shouldReceive('where')->once()->with('entry.management_number', 'like', '%'.$salary.'%')->andReturnSelf();
        $query->shouldReceive('where')->once()->with('entry.management_number', 'like', '%'.$bonus.'%')->andReturnSelf();
        $query->shouldReceive('whereBetween')->once()->with('entry.occurred_at', [sprintf('2026-%02d-01', $month), sprintf('2026-%02d-31', $month)])->andReturnSelf();
        $query->shouldReceive('orderBy')->times(6)->andReturnSelf();
        $query->shouldReceive('get')->times(3)->andReturn(collect());
        $data = (new AccountingV2Controller($sales))->sakuraRewardPrint(Request::create('/', 'GET', [
            'date_from' => sprintf('2026-%02d-01', $month), 'date_to' => sprintf('2026-%02d-31', $month),
        ]))->getData();
        self::assertSame(sprintf('2026-%02d', $month), $data['targetMonth']);
    }

    public static function bonusNames(): array
    {
        return [['2026/8月賞与'], ['2026/8月夏季賞与'], ['2026/8月冬季賞与']];
    }

    #[DataProvider('bonusNames')]
    public function test_bonus_and_related_social_costs_follow_management_month_not_occurrence(string $name): void
    {
        $controller = new AccountingV2Controller(Mockery::mock(SalesV2Service::class));
        $method = new \ReflectionMethod($controller, 'rewardCalculationRow');
        foreach (['賞与', '法定福利費'] as $account) {
            $row = (object) ['occurred_at' => '2026-07-31', 'management_number' => $name, 'debit_account_title' => $account, 'debit_amount' => 100];
            $july = $method->invoke($controller, $row, Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31')->endOfDay(), '2026/8月給与', '2026/7月賞与');
            $august = $method->invoke($controller, $row, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31')->endOfDay(), '2026/9月給与', '2026/8月賞与');
            self::assertFalse($july['is_target_reward_period']);
            self::assertTrue($august['is_target_reward_period']);
            self::assertSame($name, $august['management_number']);
            self::assertSame(100.0, $august['expense_amount']);
        }
    }
}
