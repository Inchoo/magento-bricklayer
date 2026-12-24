<?php

/**
 * Copyright (c) Inchoo. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Inchoo\MagentoBricklayer\Tests\Unit\Integration;

use Inchoo\MagentoBricklayer\Application;
use Inchoo\MagentoBricklayer\Integration\McpConfigWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class McpConfigWriterTest extends TestCase
{
    private const DDEV_ENTRY = [
        'command' => 'ddev',
        'args' => ['exec', 'php', 'vendor/bin/bricklayer-mcp'],
    ];

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/mcp_config_writer_test_' . uniqid();
        mkdir($this->tmpDir . '/.idea', 0755, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmpDir);
    }

    /** @return array<string, array{string, string}> */
    public static function jsonConfigs(): array
    {
        return [
            '.mcp.json' => ['writeMcpConfig', '/.mcp.json'],
            '.idea/mcp.json' => ['writePhpStormConfig', '/.idea/mcp.json'],
        ];
    }

    #[DataProvider('jsonConfigs')]
    public function testItCreatesTheConfigWhenNoneExists(string $method, string $path): void
    {
        (new McpConfigWriter($this->tmpDir))->$method('ddev');

        $this->assertSame(
            ['mcpServers' => ['magento-bricklayer' => self::DDEV_ENTRY]],
            $this->readJson($path)
        );
    }

    #[DataProvider('jsonConfigs')]
    public function testItPreservesOtherServersAndSettings(string $method, string $path): void
    {
        $this->write($path, <<<'JSON'
        {
            "note": "Köln",
            "ratio": 1.0,
            "mcpServers": {
                "playwright": {"command": "npx", "args": ["-y", "@playwright/mcp@latest"], "env": {}},
                "magento-bricklayer": {"command": "stale", "args": ["old"], "cwd": "/old"},
                "docs": {"type": "http", "url": "https://example.com/mcp"}
            }
        }
        JSON);

        $writer = new McpConfigWriter($this->tmpDir);
        $writer->$method('ddev');

        $json = (string) file_get_contents($this->tmpDir . $path);
        $data = $this->readJson($path);

        $this->assertSame(['note', 'ratio', 'mcpServers'], array_keys($data));
        $this->assertSame(['playwright', 'magento-bricklayer', 'docs'], array_keys($data['mcpServers']));
        $this->assertSame(['-y', '@playwright/mcp@latest'], $data['mcpServers']['playwright']['args']);
        $this->assertSame('https://example.com/mcp', $data['mcpServers']['docs']['url']);

        // The stale entry is replaced as a whole
        $this->assertSame(self::DDEV_ENTRY, $data['mcpServers']['magento-bricklayer']);

        // Values keep their JSON form
        $this->assertStringContainsString('"env": {}', $json);
        $this->assertStringContainsString('"note": "Köln"', $json);
        $this->assertStringContainsString('"ratio": 1.0', $json);

        // Idempotent: a second run must not change the file
        $writer->$method('ddev');
        $this->assertSame($json, (string) file_get_contents($this->tmpDir . $path));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function documentsWithoutUsableServers(): array
    {
        return [
            'no mcpServers key' => ['{"note": "keep"}', ['note' => 'keep']],
            'mcpServers is a list' => ['{"mcpServers": []}', []],
            'mcpServers is null' => ['{"mcpServers": null}', []],
            'empty object' => ['{}', []],
            'empty file' => ['', []],
            'invalid JSON' => ['{"mcpServers": {', []],
            'not an object' => ['["a"]', []],
        ];
    }

    /** @param array<string, mixed> $kept */
    #[DataProvider('documentsWithoutUsableServers')]
    public function testItWritesAValidConfigWhenThereAreNoServersToMerge(string $existing, array $kept): void
    {
        $this->write('/.mcp.json', $existing);

        (new McpConfigWriter($this->tmpDir))->writeMcpConfig('ddev');

        $this->assertSame(
            $kept + ['mcpServers' => ['magento-bricklayer' => self::DDEV_ENTRY]],
            $this->readJson('/.mcp.json')
        );
    }

    public function testInstallWithForceKeepsOtherServers(): void
    {
        mkdir($this->tmpDir . '/app/etc', 0755, true);
        mkdir($this->tmpDir . '/bin');
        touch($this->tmpDir . '/app/bootstrap.php');
        touch($this->tmpDir . '/app/etc/env.php');
        touch($this->tmpDir . '/bin/magento');
        $this->write('/.mcp.json', '{"mcpServers": {"playwright": {"command": "npx"}}}');

        $tester = new CommandTester((new Application())->find('install'));
        $tester->execute([
            '--magento-root' => $this->tmpDir,
            '--agents' => ['claude-code'],
            '--env' => 'native',
            '--force' => true,
        ]);

        $this->assertSame(
            ['playwright', 'magento-bricklayer'],
            array_keys($this->readJson('/.mcp.json')['mcpServers'])
        );
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($this->tmpDir . $path, $content);
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        return json_decode(
            (string) file_get_contents($this->tmpDir . $path),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }
}
