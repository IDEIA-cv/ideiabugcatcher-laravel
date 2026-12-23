<?php

namespace IdeiaCv\BugCatcher\Tests;

use IdeiaCv\BugCatcher\Support\EnvFile;
use IdeiaCv\BugCatcher\Transport\HttpTransport;

/** Talks to tests/stubs/server.php over real HTTP. */
class ConnectCommandTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $url;

    private static string $log;

    private string $dir;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$url = 'http://'.$address;
        self::$log = tempnam(sys_get_temp_dir(), 'ibc');
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__.'/stubs/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['IBC_STUB_LOG' => self::$log] + getenv()
        );
        for ($i = 0; $i < 100 && ! ($up = @stream_socket_client('tcp://'.$address)); $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(self::$log);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(self::$log, '');
        $this->dir = sys_get_temp_dir().'/ibc-'.uniqid();
        mkdir($this->dir);
        $this->app->useEnvironmentPath($this->dir);
        $this->env("APP_NAME=Loja\nAPP_KEY=x");
        config(['ideiabugcatcher.api_key' => null, 'app.name' => 'Loja Online']);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/.env');
        rmdir($this->dir);
        parent::tearDown();
    }

    private function env(?string $write = null): string
    {
        if ($write !== null) {
            file_put_contents($this->dir.'/.env', $write);
        }

        return file_get_contents($this->dir.'/.env');
    }

    /** @return list<array<string, mixed>> */
    private function requests(): array
    {
        return array_map(fn ($line) => json_decode($line, true), file(self::$log, FILE_IGNORE_NEW_LINES));
    }

    public function test_a_pin_configures_the_project_and_sends_a_test_error_with_the_new_key(): void
    {
        $this->artisan('ideiabugcatcher:connect', ['pin' => 'GOOD-2345', '--endpoint' => self::$url.'/'])
            ->expectsOutputToContain('«Loja»')
            ->expectsOutputToContain('Recebido (202)')
            ->assertExitCode(0);

        $this->assertSame("APP_NAME=Loja\nAPP_KEY=x\nIDEIABUGCATCHER_API_KEY=abcdef0123456789abcdef0123456789\nIDEIABUGCATCHER_ENDPOINT=".self::$url."\n", $this->env());

        [$connect, $event] = $this->requests();
        $this->assertSame('/api/v1/connect', $connect['path']);
        $this->assertNull($connect['key']);
        $this->assertSame('Loja Online', $connect['data']['app_name']);
        $this->assertSame('testing', $connect['data']['environment']);
        $this->assertSame('/api/v1/events', $event['path']);
        $this->assertSame('abcdef0123456789abcdef0123456789', $event['key']);
    }

    public function test_the_pin_is_asked_for_when_missing(): void
    {
        $this->artisan('ideiabugcatcher:connect', ['--endpoint' => self::$url])
            ->expectsQuestion('PIN (gerado na página do projeto)', ' GOOD-2345 ')
            ->assertExitCode(0);
        $this->assertStringContainsString('IDEIABUGCATCHER_API_KEY=abcdef', $this->env());
    }

    public function test_an_existing_key_is_kept_and_the_pin_not_used_unless_confirmed(): void
    {
        $env = $this->env("IDEIABUGCATCHER_API_KEY=old\n");
        config(['ideiabugcatcher.api_key' => 'old']);
        $question = 'Este projeto já tem uma chave do IdeiaBugCatcher. Substituir?';

        $this->artisan('ideiabugcatcher:connect', ['pin' => 'GOOD-2345', '--endpoint' => self::$url])->expectsConfirmation($question, 'no')->assertExitCode(1);
        $this->assertSame($env, $this->env());
        $this->assertSame([], $this->requests());

        $this->artisan('ideiabugcatcher:connect', ['pin' => 'GOOD-2345', '--endpoint' => self::$url, '--force' => true])->assertExitCode(0);
        $this->assertStringNotContainsString('=old', $this->env());
    }

    public function test_refusals_and_bad_answers_leave_the_env_alone(): void
    {
        $env = $this->env();

        foreach ([
            ['USED-2345', self::$url, 'PIN inválido, expirado ou já usado.'],
            ['EVIL-2345', self::$url, 'Resposta inesperada'],
            ['GOOD-2345', self::$url.'/outro', 'não aceita ligação por PIN'],
            ['GOOD-2345', self::$url.'/moved', 'redirecionou'],
            ['GOOD-2345', 'http://bug.example.com', 'Use https://'],
            ['GOOD-2345', 'http://localhost.example.com', 'Use https://'],
            ['GOOD-2345', "https://x\n", 'inválido'],
            ['GOOD-2345', 'http://127.0.0.1:1', 'Servidor inacessível'],
            ['GOOD-2345', "http://x\nA=1", 'inválido'],
            ['GOOD-2345', 'ftp://x', 'inválido'],
        ] as [$pin, $endpoint, $message]) {
            $this->artisan('ideiabugcatcher:connect', ['pin' => $pin, '--endpoint' => $endpoint])->expectsOutputToContain($message)->assertExitCode(1);
            $this->assertSame($env, $this->env());
        }
    }

    public function test_without_a_writable_env_file_the_lines_are_shown(): void
    {
        unlink($this->dir.'/.env');

        $this->artisan('ideiabugcatcher:connect', ['pin' => 'GOOD-2345', '--endpoint' => self::$url])
            ->expectsOutputToContain('IDEIABUGCATCHER_API_KEY=abcdef0123456789abcdef0123456789')
            ->assertExitCode(0);
        $this->assertFileDoesNotExist($this->dir.'/.env');
    }

    public function test_env_values_are_replaced_in_place(): void
    {
        $this->env("# IDEIABUGCATCHER_API_KEY=comentada\r\nexport IDEIABUGCATCHER_API_KEY=\"velha\"\r\nMY_IDEIABUGCATCHER_API_KEY=z\r\nB=2");
        $this->assertTrue((new EnvFile($this->dir.'/.env'))->set(['IDEIABUGCATCHER_API_KEY' => 'nova', 'C' => '$1']));
        $this->assertSame("# IDEIABUGCATCHER_API_KEY=comentada\r\nIDEIABUGCATCHER_API_KEY=nova\r\nMY_IDEIABUGCATCHER_API_KEY=z\r\nB=2\r\nC=\$1\r\n", $this->env());
    }

    public function test_the_env_file_is_replaced_whole_keeping_its_permissions_and_link(): void
    {
        $real = $this->dir.'/shared.env';
        rename($this->dir.'/.env', $real);
        chmod($real, 0640);
        symlink($real, $this->dir.'/.env');

        try {
            $this->assertTrue((new EnvFile($this->dir.'/.env'))->set(['IDEIABUGCATCHER_API_KEY' => 'nova']));

            $this->assertTrue(is_link($this->dir.'/.env'));
            $this->assertSame("APP_NAME=Loja\nAPP_KEY=x\nIDEIABUGCATCHER_API_KEY=nova\n", file_get_contents($real));
            clearstatcache();
            $this->assertSame(0640, fileperms($real) & 0777);
            $this->assertSame(['.', '..', '.env', 'shared.env'], scandir($this->dir));
        } finally {
            @unlink($real);
        }
    }

    public function test_the_stream_fallback_returns_the_same(): void
    {
        $viaStream = new \ReflectionMethod(HttpTransport::class, 'viaStream');
        $viaStream->setAccessible(true);
        $transport = new HttpTransport(self::$url, 'k');
        [$status, $body] = $viaStream->invoke($transport, self::$url.'/api/v1/connect', '{"pin":"GOOD-2345"}', ['Content-Type: application/json']);

        $this->assertSame(201, $status);
        $this->assertStringContainsString('api_key', $body);

        // A redirect is not followed, as with cURL.
        [$status] = $viaStream->invoke($transport, self::$url.'/moved/api/v1/connect', '{"pin":"GOOD-2345"}', ['Content-Type: application/json']);
        $this->assertSame(301, $status);
    }
}
