<?php

declare(strict_types=1);

namespace Raad\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raad\ApiException;
use Raad\Controllers\JobController;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\JobRunner;

/**
 * Unit and integration tests for JobRunner and JobController.
 */
final class JobRunnerTest extends TestCase
{
    private string $tempDir;
    private DB $db;
    private ?string $prevInstallDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prevInstallDir = getenv('RAAD_INSTALL_DIR') !== false ? (string) getenv('RAAD_INSTALL_DIR') : null;
        $this->tempDir = sys_get_temp_dir() . '/raad_job_test_' . bin2hex(random_bytes(6));

        mkdir($this->tempDir . '/modules/webserver_composer', 0755, true);
        mkdir($this->tempDir . '/data/jobs', 0700, true);

        putenv('RAAD_INSTALL_DIR=' . $this->tempDir);

        DB::resetInstance();
        $this->db = DB::getInstance($this->tempDir . '/data/metrics.db');
        $schema   = dirname(__DIR__, 3) . '/data/schema.sql';
        $this->db->initSchema($schema);
    }

    protected function tearDown(): void
    {
        DB::resetInstance();
        if ($this->prevInstallDir === null) {
            putenv('RAAD_INSTALL_DIR');
        } else {
            putenv('RAAD_INSTALL_DIR=' . $this->prevInstallDir);
        }

        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function testIsAsyncRequestDetectsQueryAndBodyFlags(): void
    {
        self::assertFalse(JobRunner::isAsyncRequest([]));
        self::assertFalse(JobRunner::isAsyncRequest(['async' => '0']));
        self::assertTrue(JobRunner::isAsyncRequest(['async' => '1']));
        self::assertTrue(JobRunner::isAsyncRequest(['async' => 'true']));
        self::assertTrue(JobRunner::isAsyncRequest(['_body' => ['async' => true]]));
    }

    public function testStartSequenceRejectsEmptySteps(): void
    {
        $runner = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');

        $this->expectException(InvalidArgumentException::class);
        $runner->startSequence('empty', []);
    }

    public function testStartSequenceRejectsUnknownScriptKey(): void
    {
        $runner = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');

        $this->expectException(InvalidArgumentException::class);
        $runner->startSequence('bad script', [[
            'script_key' => 'rm_rf_root',
            'args'       => [],
        ]]);
    }

    public function testStartSequenceRejectsDisallowedPostConfigKey(): void
    {
        $script = $this->createFakeScript(
            'modules/webserver_composer/apply_pattern_nginx_apache.sh',
            "#!/usr/bin/env bash\necho ok\n"
        );
        self::assertFileExists($script);

        $runner = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');

        $this->expectException(InvalidArgumentException::class);
        $runner->startSequence(
            'bad config',
            [['script_key' => 'apply_pattern_nginx_apache', 'args' => []]],
            ['arbitrary_secret_key' => 'pwned']
        );
    }

    public function testGetStatusRejectsInvalidJobIdFormat(): void
    {
        $runner = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Invalid job id format.');
        $runner->getStatus('../etc/passwd', 0);
    }

    public function testGetStatusReturnsNotFoundForUnknownId(): void
    {
        $runner = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Job not found');
        $runner->getStatus(str_repeat('a', 24), 0);
    }

    public function testBackgroundJobStreamsOutputStripsBackupMarkersAndAppliesPostConfig(): void
    {
        $this->createFakeScript(
            'modules/webserver_composer/apply_pattern_nginx_apache.sh',
            "#!/usr/bin/env bash\n"
            . "echo 'step-line-1'\n"
            . "echo '@@RAAD_BACKUP@@ /opt/raad/backups/nginx.conf.bak /etc/nginx/nginx.conf' >&2\n"
            . "sleep 0.2\n"
            . "echo 'step-line-2'\n"
            . "exit 0\n"
        );

        $jobs   = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');
        $ctrl   = new JobController($jobs);
        $started = $jobs->startSequence(
            'تطبيق نمط',
            [['script_key' => 'apply_pattern_nginx_apache', 'args' => [], 'label' => 'nginx_apache']],
            ['webserver_pattern' => 'nginx_apache']
        );

        self::assertArrayHasKey('id', $started);
        self::assertSame('running', $started['status']);

        $offset    = 0;
        $collected = '';
        $finalSnap = null;
        $deadline  = microtime(true) + 6.0;

        while (microtime(true) < $deadline) {
            $snap = $ctrl->show(['id' => $started['id'], 'offset' => (string) $offset]);
            if ($snap['output'] !== '') {
                $collected .= $snap['output'];
            }
            $offset = $snap['offset'];
            if ($snap['finished'] === true) {
                $finalSnap = $snap;
                break;
            }
            usleep(50000);
        }

        self::assertNotNull($finalSnap, 'Job should finish before timeout');
        self::assertTrue($finalSnap['job_success']);
        self::assertSame('completed', $finalSnap['job']['status']);
        self::assertSame(0, $finalSnap['job']['exit_code']);

        self::assertStringContainsString('step-line-1', $collected);
        self::assertStringContainsString('step-line-2', $collected);
        self::assertStringNotContainsString('@@RAAD_BACKUP@@', $collected);

        // Post-config saved on exit 0
        self::assertSame('nginx_apache', $this->db->getConfig('webserver_pattern'));

        // Backup snapshot saved into change_log
        $stmt = $this->db->getPdo()->prepare('SELECT snapshot_path, original_path, rolled_back FROM change_log WHERE id = :id');
        $stmt->execute([':id' => $started['change_log_id']]);
        $row = $stmt->fetch();
        self::assertIsArray($row);
        self::assertSame('/opt/raad/backups/nginx.conf.bak', $row['snapshot_path']);
        self::assertSame('/etc/nginx/nginx.conf', $row['original_path']);
        self::assertSame(0, (int) $row['rolled_back']);

        // Listing returns the job
        $list = $ctrl->index(['limit' => '5']);
        self::assertNotEmpty($list['jobs']);
        self::assertSame($started['id'], $list['jobs'][0]['id']);
    }

    public function testFailedBackgroundJobMarksRollbackAndDoesNotApplyPostConfig(): void
    {
        $this->createFakeScript(
            'modules/webserver_composer/apply_pattern_nginx_apache.sh',
            "#!/usr/bin/env bash\n"
            . "echo 'failing step'\n"
            . "exit 7\n"
        );

        $jobs    = new JobRunner(new CommandRunner($this->db), $this->db, $this->tempDir . '/data/jobs');
        $started = $jobs->startSequence(
            'failing test',
            [['script_key' => 'apply_pattern_nginx_apache', 'args' => []]],
            ['webserver_pattern' => 'nginx_apache']
        );

        $offset    = 0;
        $collected = '';
        $finalSnap = null;
        $deadline  = microtime(true) + 6.0;

        while (microtime(true) < $deadline) {
            $snap = $jobs->getStatus($started['id'], $offset);
            $collected .= $snap['output'];
            $offset = $snap['offset'];
            if ($snap['finished']) {
                $finalSnap = $snap;
                break;
            }
            usleep(50000);
        }

        self::assertNotNull($finalSnap);
        self::assertFalse($finalSnap['job_success']);
        self::assertSame('failed', $finalSnap['job']['status']);
        self::assertSame(7, $finalSnap['job']['exit_code']);
        self::assertStringContainsString('failing step', $collected);
        self::assertNull($this->db->getConfig('webserver_pattern'));

        $stmt = $this->db->getPdo()->prepare('SELECT rolled_back, snapshot_reason FROM change_log WHERE id = :id');
        $stmt->execute([':id' => $started['change_log_id']]);
        $row = $stmt->fetch();
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['rolled_back']);
        self::assertSame('exec_failed', $row['snapshot_reason']);
    }

    private function createFakeScript(string $relativePath, string $content): string
    {
        $full = $this->tempDir . '/' . ltrim($relativePath, '/');
        $dir  = dirname($full);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($full, $content);
        chmod($full, 0755);
        return $full;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
