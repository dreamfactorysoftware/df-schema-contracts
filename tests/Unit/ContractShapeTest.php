<?php

namespace DreamFactory\Core\SchemaContracts\Tests\Unit;

use DreamFactory\Core\SchemaContracts\Enforcement\ContractShape;
use PHPUnit\Framework\TestCase;

class ContractShapeTest extends TestCase
{
    private static function allowed(): array
    {
        return ContractShape::allowedKeys([
            'fields' => [['name' => 'id'], ['name' => 'status'], ['name' => 'total_amount'], ['name' => 'code_fk', 'alias' => 'code']],
            'relationships' => [['name' => 'customers_by_customer_id']],
        ]);
    }

    public function testAllowedKeysCoverNamesAliasesAndRelationships(): void
    {
        $this->assertSame(
            ['id', 'status', 'total_amount', 'code', 'code_fk', 'customers_by_customer_id'],
            array_keys(self::allowed())
        );
    }

    /** Keys of $row that stay when the request asked for $fields. */
    private static function kept(mixed $fields, array $row, ?array $allowed = null): array
    {
        return array_keys(array_intersect_key($row, ContractShape::withRequestedAggregates($allowed ?? self::allowed(), $fields)));
    }

    public function testRequestedAggregatesOverContractColumnsStay(): void
    {
        $fields = 'status,SUM(total_amount), count(*),AVG( code ),MAX(secret)';
        $this->assertSame(
            ['status', 'SUM_total_amount', 'COUNT_ALL', 'AVG_code'],
            self::kept($fields, ['status' => 'pending', 'SUM_total_amount' => 629.98, 'COUNT_ALL' => 1, 'AVG_code' => 2, 'MAX_secret' => 'x'])
        );
        // PostgreSQL folds the unquoted names to lower case, others to upper case.
        $this->assertSame(
            ['status', 'sum_total_amount', 'count_all', 'avg_code'],
            self::kept(explode(',', $fields), ['status' => 1, 'sum_total_amount' => 1, 'count_all' => 1, 'avg_code' => 2, 'max_secret' => 'x'])
        );
        $this->assertSame(['SUM_TOTAL_AMOUNT'], self::kept('SUM(total_amount)', ['SUM_TOTAL_AMOUNT' => 1]));
        $this->assertSame(['SUM_net_pay'], self::kept('SUM(net pay)', ['SUM_net_pay' => 1], ['net pay' => true]));
        $this->assertSame(['SUM_amountDue'], self::kept('sum(amountdue)', ['SUM_amountDue' => 1], ['amountDue' => true]));
    }

    public function testColumnsNamedLikeAnAggregateAreTreatedAsColumns(): void
    {
        $row = ['id' => 1, 'MAX_total_amount' => 9, 'sum_total_amount' => 9, 'COUNT_ALL' => 9];
        $this->assertSame(['id'], self::kept('*', $row));
        $this->assertSame(['id'], self::kept(null, $row));
        $this->assertSame(['id'], self::kept('id,MAX_total_amount', $row));
    }

    public function testAKeySharedWithSomethingOutsideTheContractIsDropped(): void
    {
        $allowed = ['id' => true, 'net pay' => true, 'SUM_secret' => true];
        $this->assertSame([], self::kept('SUM(net pay),SUM(net_pay)', ['SUM_net_pay' => 1500], $allowed));
        $this->assertSame([], self::kept('SUM(net pay),sum_net_pay', ['sum_net_pay' => 1500], $allowed));
        $this->assertSame([], self::kept('SUM(secret)', ['SUM_secret' => 5], $allowed));
        $this->assertSame(['SUM_secret'], self::kept('SUM_secret', ['SUM_secret' => 5], $allowed));
    }

    public function testModelTableIsTrimmedToTheContract(): void
    {
        $entry = [
            'columns' => [['name' => 'id'], ['name' => 'status'], ['name' => 'secret'], ['name' => 'code', 'column' => 'code_fk']],
            'row_count' => 2,
            'sample_data' => [['id' => 1, 'status' => 'pending', 'secret' => 'SHOULD-BE-HIDDEN']],
            'enum_values' => ['status' => ['pending'], 'secret' => ['x']],
        ];
        $shaped = ContractShape::shapeModelTable($entry, self::allowed());
        $this->assertSame(['id', 'status', 'code'], array_column($shaped['columns'], 'name'));
        $this->assertSame([['id' => 1, 'status' => 'pending']], $shaped['sample_data']);
        $this->assertSame(['status' => ['pending']], $shaped['enum_values']);
        $this->assertSame(2, $shaped['row_count']);
    }

    public function testModelColumnsFollowTheSameAliasRuleAsRecords(): void
    {
        $entry = [
            'columns' => [['name' => 'id'], ['name' => 'order_status', 'column' => 'status']],
            'sample_data' => [['id' => 1, 'order_status' => 'shipped']],
            'enum_values' => ['order_status' => ['shipped']],
        ];
        $locked = ContractShape::allowedKeys(['fields' => [['name' => 'id'], ['name' => 'status', 'alias' => 'order_status']]]);
        $this->assertSame($entry, ContractShape::shapeModelTable($entry, $locked));

        // Alias set after the contract was locked: the API does not return the column, so it is not listed.
        $before = ContractShape::allowedKeys(['fields' => [['name' => 'id'], ['name' => 'status']]]);
        $this->assertSame(
            ['columns' => [['name' => 'id']], 'sample_data' => [['id' => 1]]],
            ContractShape::shapeModelTable($entry, $before)
        );
    }
}
