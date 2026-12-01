<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FixedAssetsMysqlTestDatabase
{
    public static function verify(array $config, string $environment, string $schema, string $serverUuid): void
    {
        if ($environment !== 'testing'
            || ($config['driver'] ?? null) !== 'mysql'
            || ($config['host'] ?? null) !== '127.0.0.1'
            || (int) ($config['port'] ?? 0) < 1024
            || ! empty($config['url'])
            || ! empty($config['unix_socket'])
            || isset($config['read']) || isset($config['write'])
            || ! preg_match('/\Aassab_fa_r3_test_[a-f0-9]{12}\z/', $schema)
            || ($config['database'] ?? null) !== $schema
            || ($config['username'] ?? null) !== $schema
            || ! preg_match('/\A[a-f0-9-]{36}\z/', $serverUuid)) {
            throw new RuntimeException('Refusing to use a database outside the dedicated R3 MySQL test configuration.');
        }
    }

    public static function assertIsolated(): void
    {
        $schema = (string) getenv('FA_R3_MYSQL_DATABASE');
        $serverUuid = (string) getenv('FA_R3_MYSQL_SERVER_UUID');
        // Check the raw connection configuration before opening any connection.
        $name = config('database.default');
        self::verify(config("database.connections.{$name}", []), app()->environment(), $schema, $serverUuid);
        $server = DB::connection($name)->selectOne(
            'SELECT DATABASE() AS schema_name, @@server_uuid AS server_uuid, VERSION() AS version, CURRENT_USER() AS account',
            [],
            false,
        );
        if ($server->schema_name !== $schema || $server->server_uuid !== $serverUuid
            || explode('@', $server->account, 2)[0] !== $schema
            || ! preg_match('/\A8\.4\./', $server->version)) {
            throw new RuntimeException('The live MySQL server or schema does not match the disposable R3 instance.');
        }
    }
}
