<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Database;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Database::transaction() must nest: repositories that open their own
 * transaction (createNext, label sync, ...) are now called from inside a
 * service-level one.
 */
final class TransactionTest extends DatabaseTestCase
{
    private function database(): Database
    {
        return $this->app()->getContainer()->get(Database::class);
    }

    private function insertKey(string $slug): void
    {
        $this->database()->connection()->prepare(
            "INSERT INTO settings (`key`, `value`) VALUES (:k, 'x')"
        )->execute(['k' => 'tx_test.' . $slug]);
    }

    /** @return list<string> */
    private function keys(): array
    {
        return $this->pdo()->query("SELECT `key` FROM settings WHERE `key` LIKE 'tx_test.%' ORDER BY `key`")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    protected function tearDown(): void
    {
        $this->pdo()->exec("DELETE FROM settings WHERE `key` LIKE 'tx_test.%'");
        parent::tearDown();
    }

    public function testNestedTransactionsCommitTogether(): void
    {
        $db = $this->database();

        $db->transaction(function () use ($db): void {
            $this->insertKey('outer');

            $db->transaction(function () use ($db): void {
                $this->insertKey('inner');
                self::assertSame(2, $db->transactionLevel());
            });
        });

        self::assertSame(0, $db->transactionLevel());
        self::assertSame(['tx_test.inner', 'tx_test.outer'], $this->keys());
    }

    public function testACaughtInnerFailureRollsBackOnlyTheInnerPart(): void
    {
        $db = $this->database();

        $db->transaction(function () use ($db): void {
            $this->insertKey('outer');

            try {
                $db->transaction(function (): void {
                    $this->insertKey('inner');

                    throw new RuntimeException('inner failed');
                });
            } catch (RuntimeException) {
                // handled - outer work continues
            }

            $this->insertKey('after');
        });

        self::assertSame(['tx_test.after', 'tx_test.outer'], $this->keys());
    }

    public function testAnUncaughtInnerFailureRollsBackEverything(): void
    {
        $db = $this->database();

        try {
            $db->transaction(function () use ($db): void {
                $this->insertKey('outer');

                $db->transaction(function (): void {
                    $this->insertKey('inner');

                    throw new RuntimeException('inner failed');
                });
            });
            self::fail('The failure should have propagated.');
        } catch (RuntimeException) {
        }

        self::assertSame(0, $db->transactionLevel());
        self::assertSame([], $this->keys());

        // The connection is usable for a fresh transaction afterwards.
        $db->transaction(fn () => $this->insertKey('again'));
        self::assertSame(['tx_test.again'], $this->keys());
    }
}
