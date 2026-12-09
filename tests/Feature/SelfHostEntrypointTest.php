<?php

namespace Tests\Feature;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** The self-host container's entrypoint, run with stubs for the commands it calls. */
class SelfHostEntrypointTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/fw-entrypoint-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/bin');
        $script = File::get(base_path('docker/selfhost/entrypoint.sh'));
        File::put($this->dir.'/entrypoint.sh', str_replace("\ncd /app\n", "\ncd \"\$(dirname \"\$0\")\"\n", $script));
        foreach ([
            'ip' => 'echo "default via 172.18.0.1 dev eth0"',
            'php' => 'exit 0',
            'docker-php-entrypoint' => 'echo started',
        ] as $name => $body) {
            File::put($this->dir.'/bin/'.$name, "#!/bin/sh\n{$body}\n");
            chmod($this->dir.'/bin/'.$name, 0755);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function start(array $env): ProcessResult
    {
        return Process::env($env + ['PATH' => $this->dir.'/bin:/usr/bin:/bin', 'APP_KEY' => 'base64:x', 'FW_PREPARE_DATABASE' => 'false'])
            ->run(['sh', $this->dir.'/entrypoint.sh', 'frankenphp']);
    }

    public function test_single_user_mode_refuses_to_start_unless_bound_to_loopback(): void
    {
        foreach ([null, '0.0.0.0', '192.168.1.20'] as $bind) {
            $result = $this->start(['FW_SINGLE_USER' => 'true'] + ($bind === null ? [] : ['HTTP_BIND' => $bind]));
            $this->assertSame(1, $result->exitCode(), (string) $bind);
            $this->assertStringContainsString('needs HTTP_BIND=127.0.0.1', $result->errorOutput());
            $this->assertStringNotContainsString('started', $result->output());
        }

        $result = $this->start(['FW_SINGLE_USER' => 'true', 'HTTP_BIND' => '127.0.0.1']);
        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString('signing in requests from 172.18.0.1', $result->errorOutput());
        $this->assertStringContainsString('started', $result->output());
    }

    public function test_a_shared_server_starts_on_any_address(): void
    {
        $result = $this->start(['HTTP_BIND' => '0.0.0.0']);
        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString('started', $result->output());
    }
}
