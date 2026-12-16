<?php

namespace DreamFactory\Core\SchemaContracts\Tests\Unit;

use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\SchemaContracts\Handlers\Events\EnforcementEventHandler;
use PHPUnit\Framework\TestCase;

/** Contracts are stored by database table name; requests name the table as the API does. */
class EnforcementEventHandlerTest extends TestCase
{
    public function testRequestTableNameIsResolvedToTheDatabaseName(): void
    {
        $handler = new class extends EnforcementEventHandler {
            public int $lists = 0;

            protected function serviceTables(string $service): iterable
            {
                $this->lists++;

                return [
                    new TableSchema(['name' => 'members', 'alias' => 'People']),
                    new TableSchema(['name' => 'Claims']),
                    new TableSchema(['name' => 'inventory.stock']),
                ];
            }

            public function resolve(string $table): string
            {
                return $this->databaseTable('db', $table);
            }
        };
        $this->assertSame('members', $handler->resolve('People'));
        $this->assertSame('members', $handler->resolve('people'));
        $this->assertSame('Claims', $handler->resolve('claims'));
        $this->assertSame('inventory.stock', $handler->resolve('inventory.stock'));
        $this->assertSame('unknown', $handler->resolve('unknown'));
        $this->assertSame(1, $handler->lists, 'the table list is read once per request');
    }
}
