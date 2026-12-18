<?php

namespace Tests;

use Fetcher\FetcherCache;
use Fetcher\MySqlFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\MysqlDbHelper;
use Tests\MySqlFetchers\PersonFetcher;

require __DIR__.'/../vendor/autoload.php';

class MySqlConnectionTest extends TestCase
{
    private int $factoryCalls = 0;

    protected function setUp(): void
    {
        FetcherCache::Setup('tests/cache', 'tests/MySqlFetchers', 'Tests\\MySqlFetchers');
        FetcherCache::CacheFetchers();

        $this->factoryCalls = 0;
        MySqlFetcher::setConnection(function () {
            $this->factoryCalls++;
            return new \PDO('mysql:host=mysql:3306;dbname=db_app;charset=utf8', 'root', 'p0epsteen');
        });
    }

    protected function tearDown(): void
    {
        MySqlFetcher::setConnection(MysqlDbHelper::client());
    }

    public static function errorHandlers(): array
    {
        return [
            'plain php' => [false],
            'laravel style warnings as exceptions' => [true],
        ];
    }

    #[DataProvider('errorHandlers')]
    public function testReconnectsAndRetriesOnceWhenConnectionWasKilled(bool $warningsAsExceptions)
    {
        PersonFetcher::build()->where('id', 1)->get();
        $this->killFetcherConnection();

        $this->installErrorHandler($warningsAsExceptions);
        try {
            $result = @PersonFetcher::build()->where('id', 1)->get();
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $result);
        $this->assertSame(2, $this->factoryCalls);
    }

    public function testDoesNotPingBeforeEachQuery()
    {
        PersonFetcher::build()->where('id', 1)->get();
        $before = $this->sessionQuestions();

        PersonFetcher::build()->where('id', 1)->get();

        $this->assertSame(2, $this->sessionQuestions() - $before, 'one fetcher query plus the SHOW STATUS itself');
    }

    public function testDoesNotReconnectInsideTransaction()
    {
        PersonFetcher::build()->where('id', 1)->get();
        MySqlFetcher::$connection->beginTransaction();
        $this->killFetcherConnection();

        try {
            @PersonFetcher::build()->where('id', 1)->get();
            $this->fail('expected the lost connection to surface');
        } catch (\Exception $e) {
            $this->assertSame(1, $this->factoryCalls);
        }
    }

    public function testDoesNotReconnectWithoutFactory()
    {
        $pdo = new \PDO('mysql:host=mysql:3306;dbname=db_app;charset=utf8', 'root', 'p0epsteen');
        MySqlFetcher::setConnection($pdo);
        PersonFetcher::build()->where('id', 1)->get();
        $this->killFetcherConnection();

        $this->expectException(\Exception::class);
        @PersonFetcher::build()->where('id', 1)->get();
    }

    private function installErrorHandler(bool $warningsAsExceptions): void
    {
        set_error_handler($warningsAsExceptions
            ? static function (int $level, string $message, string $file, int $line) {
                throw new \ErrorException($message, 0, $level, $file, $line);
            }
            : null);
    }

    private function killFetcherConnection(): void
    {
        $id = MySqlFetcher::$connection->query('SELECT CONNECTION_ID()')->fetchColumn();
        MysqlDbHelper::client()->exec('KILL ' . (int) $id);
        usleep(100_000);
    }

    private function sessionQuestions(): int
    {
        return (int) MySqlFetcher::$connection
            ->query("SHOW SESSION STATUS LIKE 'Questions'")
            ->fetch(\PDO::FETCH_NUM)[1];
    }
}
