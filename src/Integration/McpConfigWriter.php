<?php

/**
 * Copyright (c) Inchoo. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Inchoo\MagentoBricklayer\Integration;

class McpConfigWriter
{
    public function __construct(
        private readonly string $projectRoot
    ) {
    }

    /**
     * Write the shared MCP server config into .mcp.json.
     *
     * If the file already exists, only the mcpServers.magento-bricklayer entry
     * is replaced or added so that other servers and user-managed settings in
     * the same file are preserved.
     */
    public function writeMcpConfig(string $envType = 'native'): void
    {
        $this->writeJsonServerEntry($this->projectRoot . '/.mcp.json', $envType);
    }

    /**
     * Set the mcpServers.magento-bricklayer entry in a JSON config file,
     * keeping everything else. A file that does not hold a JSON object has
     * nothing that can be merged and is replaced.
     */
    private function writeJsonServerEntry(string $configPath, string $envType): void
    {
        $existing = file_exists($configPath) ? (string) file_get_contents($configPath) : '';

        // Decode to objects, not arrays: an empty {} (e.g. "env": {}) would
        // otherwise be written back as [].
        $config = json_decode($existing);
        if (!$config instanceof \stdClass) {
            $config = new \stdClass();
        }

        $servers = $config->mcpServers ?? null;
        if (!$servers instanceof \stdClass) {
            $servers = new \stdClass();
        }

        $servers->{'magento-bricklayer'} = $this->getMcpServerConfig($envType);
        $config->mcpServers = $servers;

        $json = json_encode(
            $config,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );
        file_put_contents($configPath, $json . "\n");
    }

    /** @return array<string, mixed> */
    private function getMcpServerConfig(string $envType): array
    {
        return match ($envType) {
            'ddev' => [
                'command' => 'ddev',
                'args' => ['exec', 'php', 'vendor/bin/bricklayer-mcp'],
            ],
            'hooli' => $this->buildDockerComposeConfig('../docker-compose.yml', 'apache-php'),
            'warden' => [
                'command' => 'warden',
                'args' => ['shell', '-c', 'php vendor/bin/bricklayer-mcp'],
            ],
            'docker-compose' => $this->buildDockerComposeConfig(null, $this->detectPhpService()),
            'docker' => $this->buildDockerExecConfig($this->detectContainerName()),
            default => [
                'command' => 'php',
                'args' => ['vendor/bin/bricklayer-mcp'],
            ],
        };
    }

    /** @return array<string, mixed> */
    private function buildDockerComposeConfig(?string $composeFile, string $service): array
    {
        $args = ['compose'];
        if ($composeFile !== null) {
            array_push($args, '-f', $composeFile);
        }
        $args[] = 'exec';
        $args[] = '-T';

        $user = $this->detectContainerUser();
        if ($user !== null) {
            array_push($args, '-u', $user);
        }

        array_push($args, $service, 'php', 'vendor/bin/bricklayer-mcp');

        return ['command' => 'docker', 'args' => $args];
    }

    /** @return array<string, mixed> */
    private function buildDockerExecConfig(string $container): array
    {
        $args = ['exec', '-i'];

        $user = $this->detectContainerUser();
        if ($user !== null) {
            array_push($args, '-u', $user);
        }

        array_push($args, $container, 'php', 'vendor/bin/bricklayer-mcp');

        return ['command' => 'docker', 'args' => $args];
    }

    /**
     * Detect the non-root user that should run the MCP server inside the container.
     *
     * Resolution order:
     * 1. BRICKLAYER_CONTAINER_USER env var (explicit override)
     * 2. Owner of composer.json (the user who installed Magento)
     * 3. Hooli .env APACHE_USER value
     */
    private function detectContainerUser(): ?string
    {
        $envUser = getenv('BRICKLAYER_CONTAINER_USER');
        if ($envUser !== false && $envUser !== '') {
            return $envUser;
        }

        $markerFile = $this->projectRoot . '/composer.json';
        if (file_exists($markerFile) && function_exists('posix_getpwuid')) {
            $ownerUid = fileowner($markerFile);
            if ($ownerUid !== false && $ownerUid !== 0) {
                $ownerInfo = posix_getpwuid($ownerUid);
                if ($ownerInfo !== false) {
                    return $ownerInfo['name'];
                }
            }
        }

        $parentEnv = dirname($this->projectRoot) . '/.env';
        if (file_exists($parentEnv)) {
            $content = file_get_contents($parentEnv);
            if ($content !== false && preg_match('/^APACHE_USER=(.+)$/m', $content, $matches)) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    private function detectPhpService(): string
    {
        $composeFiles = [
            $this->projectRoot . '/docker-compose.yml',
            $this->projectRoot . '/compose.yml',
            $this->projectRoot . '/docker-compose.yaml',
        ];

        foreach ($composeFiles as $file) {
            if (file_exists($file)) {
                $content = file_get_contents($file);
                if ($content === false) {
                    continue;
                }

                $phpServices = ['php', 'php-fpm', 'phpfpm', 'app', 'web', 'magento'];
                foreach ($phpServices as $service) {
                    if (preg_match('/^\s*' . preg_quote($service, '/') . ':/m', $content)) {
                        return $service;
                    }
                }
            }
        }

        return 'php';
    }

    private function detectContainerName(): string
    {
        $containerName = getenv('BRICKLAYER_CONTAINER_NAME');
        if ($containerName !== false && $containerName !== '') {
            return $containerName;
        }

        $projectName = basename($this->projectRoot);
        return $projectName . '-php';
    }

    /**
     * Write the PhpStorm MCP server config into .idea/mcp.json, preserving
     * existing content the same way as writeMcpConfig().
     */
    public function writePhpStormConfig(string $envType = 'native'): void
    {
        $ideaDir = $this->projectRoot . '/.idea';
        if (!is_dir($ideaDir)) {
            mkdir($ideaDir, 0755, true);
        }

        $this->writeJsonServerEntry($ideaDir . '/mcp.json', $envType);
    }

    /**
     * Write the Codex MCP server config into .codex/config.toml.
     *
     * Codex reads project-scoped MCP servers from .codex/config.toml (trusted
     * projects only). If the file already exists, only the
     * [mcp_servers.magento-bricklayer] section is replaced or appended so that
     * user-managed settings in the same file are preserved.
     */
    public function writeCodexConfig(string $envType = 'native'): void
    {
        $codexDir = $this->projectRoot . '/.codex';
        if (!is_dir($codexDir)) {
            mkdir($codexDir, 0755, true);
        }

        $configPath = $codexDir . '/config.toml';
        $existing = file_exists($configPath) ? (string) file_get_contents($configPath) : '';
        $section = $this->buildCodexServerSection($envType);

        $content = $this->replaceCodexServerSection($existing, $section);

        file_put_contents($configPath, rtrim($content) . "\n");
    }

    /**
     * Replace the [mcp_servers.magento-bricklayer] section in an existing
     * config, or append it, leaving user-managed settings untouched.
     */
    private function replaceCodexServerSection(string $existing, string $section): string
    {
        if ($existing === '') {
            return $section;
        }

        // A section runs until the next table header at the start of a line
        // (a bare [^\[]* would stop at the "[" inside args = [...]).
        $pattern = '/(?:^|\n)\[mcp_servers\.magento-bricklayer\].*?(?=\n\[|\z)/s';
        if (!preg_match($pattern, $existing, $match, PREG_OFFSET_CAPTURE)) {
            return rtrim($existing) . "\n\n" . $section;
        }

        [$currentSection, $offset] = $match[0];
        $isAtStartOfFile = $offset === 0;
        $replacement = ($isAtStartOfFile ? '' : "\n") . $section;

        return substr_replace($existing, $replacement, $offset, strlen($currentSection));
    }

    private function buildCodexServerSection(string $envType): string
    {
        $server = $this->getMcpServerConfig($envType);

        $args = implode(', ', array_map(
            fn(string $arg) => $this->tomlString($arg),
            $server['args']
        ));

        return implode("\n", [
            '[mcp_servers.magento-bricklayer]',
            'command = ' . $this->tomlString($server['command']),
            "args = [$args]",
            'required = true',
            'startup_timeout_sec = 30',
            'tool_timeout_sec = 120',
        ]);
    }

    /**
     * Write the Mistral Vibe MCP server config into .vibe/config.toml.
     *
     * Vibe reads project-scoped settings from ./.vibe/config.toml (falling back
     * to ~/.vibe/config.toml) and declares MCP servers as [[mcp_servers]]
     * array-of-tables entries identified by their "name" key. If the file
     * already exists, only the magento-bricklayer entry is replaced or appended
     * so that user-managed settings in the same file are preserved.
     */
    public function writeVibeConfig(string $envType = 'native'): void
    {
        $vibeDir = $this->projectRoot . '/.vibe';
        if (!is_dir($vibeDir)) {
            mkdir($vibeDir, 0755, true);
        }

        $configPath = $vibeDir . '/config.toml';
        $existing = file_exists($configPath) ? (string) file_get_contents($configPath) : '';
        $section = $this->buildVibeServerSection($envType);

        $content = $this->replaceVibeServerSection($existing, $section);

        file_put_contents($configPath, rtrim($content) . "\n");
    }

    /**
     * Replace the [[mcp_servers]] entry named magento-bricklayer in an
     * existing config, or append it, leaving user-managed settings untouched.
     */
    private function replaceVibeServerSection(string $existing, string $section): string
    {
        if ($existing === '') {
            return $section;
        }

        // An entry runs until the next table header at the start of a line
        // (a bare [^\[]* would stop at the "[" inside args = [...]).
        $pattern = '/(?:^|\n)\[\[mcp_servers\]\].*?(?=\n\[|\z)/s';
        preg_match_all($pattern, $existing, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$currentSection, $offset]) {
            if (!preg_match('/^\s*name\s*=\s*"magento-bricklayer"\s*$/m', $currentSection)) {
                continue;
            }

            $isAtStartOfFile = $offset === 0;
            $replacement = ($isAtStartOfFile ? '' : "\n") . $section;

            return substr_replace($existing, $replacement, $offset, strlen($currentSection));
        }

        return rtrim($existing) . "\n\n" . $section;
    }

    private function buildVibeServerSection(string $envType): string
    {
        $server = $this->getMcpServerConfig($envType);

        $args = implode(', ', array_map(
            fn(string $arg) => $this->tomlString($arg),
            $server['args']
        ));

        return implode("\n", [
            '[[mcp_servers]]',
            'name = "magento-bricklayer"',
            'transport = "stdio"',
            'command = ' . $this->tomlString($server['command']),
            "args = [$args]",
        ]);
    }

    private function tomlString(string $value): string
    {
        return '"' . addcslashes($value, "\"\\") . '"';
    }

    /** @return array<string> */
    public static function getAvailableEnvironmentTypes(): array
    {
        return array_keys(self::getEnvironmentTypeLabels());
    }

    /**
     * Returns the canonical env-type → human-readable label map.
     * This is the single authoritative source for both the set of supported types
     * and their display labels.
     *
     * @return array<string, string>
     */
    public static function getEnvironmentTypeLabels(): array
    {
        return [
            'native' => 'Native (no containers)',
            'ddev' => 'DDEV',
            'hooli' => 'Hooli',
            'warden' => 'Warden',
            'docker-compose' => 'Docker Compose',
            'docker' => 'Docker',
        ];
    }
}
