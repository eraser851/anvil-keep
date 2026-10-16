<?php

/*
|--------------------------------------------------------------------------
| Test database switch
|--------------------------------------------------------------------------
|
| ANVIL_TEST_DB chooses the engine the suite runs against:
|
|   sqlite   (default) an in-memory SQLite database; nothing else is needed.
|   mysql    a MySQL server named by DB_HOST, DB_DATABASE and DB_USERNAME.
|   mariadb  a MariaDB server named by the same three variables.
|
| DB_PORT and DB_PASSWORD are optional. For mysql and mariadb, if one of the
| three required variables is missing, the whole run is skipped with a message
| that names it. Any other value stops the run.
|
*/

require __DIR__.'/../vendor/autoload.php';

$setEnv = static function (string $name, string $value): void {
    putenv("{$name}={$value}");
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
};

$read = static function (string $name): string {
    $value = getenv($name);

    return $value === false ? '' : trim($value);
};

$engine = strtolower($read('ANVIL_TEST_DB'));
$engine = $engine === '' ? 'sqlite' : $engine;
$skipReason = null;

switch ($engine) {
    case 'sqlite':
        // Always in memory, whatever the surrounding environment says.
        $setEnv('DB_CONNECTION', 'sqlite');
        $setEnv('DB_DATABASE', ':memory:');
        $setEnv('DB_URL', '');
        break;

    case 'mysql':
    case 'mariadb':
        $missing = array_values(array_filter(
            ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'],
            static fn (string $name): bool => $read($name) === '',
        ));

        if ($missing !== []) {
            $skipReason = sprintf(
                'ANVIL_TEST_DB=%s needs %s in the environment; skipping this run.',
                $engine,
                implode(', ', $missing),
            );
        } else {
            $setEnv('DB_CONNECTION', $engine);
            $setEnv('DB_URL', '');
        }
        break;

    default:
        fwrite(STDERR, sprintf(
            "ANVIL_TEST_DB must be sqlite, mysql or mariadb; got \"%s\". Stopping.\n",
            $engine,
        ));
        exit(2);
}

define('ANVIL_TEST_ENGINE', $engine);
define('ANVIL_TEST_SKIP_REASON', $skipReason);
