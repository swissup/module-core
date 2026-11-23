<?php

namespace Swissup\Core\Model;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

class PatchStatus
{
    const STORAGE_KEY = 'patch_status';
    const CHECK_INTERVAL = 3600;
    const TOOL_PATH = 'vendor/bin/patch-status';
    const CACHE_KEY = 'swissup_core_patch_status_checked_at';

    private FileStorage $storage;

    private LoggerInterface $logger;

    private CacheInterface $cache;

    private ?array $result = null;

    public function __construct(FileStorage $storage, LoggerInterface $logger, CacheInterface $cache)
    {
        $this->storage = $storage;
        $this->logger = $logger;
        $this->cache = $cache;
    }

    /**
     * The stored result, or a new one when the check is due. The Security page
     * calls run() instead, to show the result right after applying patches.
     */
    public function getResult(): array
    {
        if (!$this->isCheckRequired() && $stored = $this->getStored()) {
            return $stored;
        }

        return $this->run();
    }

    public function run(): array
    {
        if ($this->result !== null) {
            return $this->result;
        }

        // Prevent parallel runs caused by multiple tabs and admin accounts. The
        // lock is held by $lock variable, and released once this method returns.
        $lock = $this->storage->lock(self::STORAGE_KEY);

        if (!$lock) {
            return $this->result = $this->getStored() ?: [
                'checked_at' => time(),
                'error' => (string) __('The check is already running, please reload the page in a minute.'),
                'unsupported' => false,
                'running' => true,
                'patches' => [],
            ];
        }

        $this->result = [
            'checked_at' => time(),
            'error' => null,
            'unsupported' => false,
            'patches' => [],
        ];

        // A request killed by the server timeout saves nothing, and the check
        // would restart on every page load. The previous result, marked as
        // checked, makes it wait for the next interval instead.
        if (!$this->save(['checked_at' => $this->result['checked_at']] + ($this->getStored() ?: $this->result))) {
            // Without the storage there is no lock and no stored result - the
            // tool would run on every admin page. The cache keeps the interval.
            $this->cache->save((string) $this->result['checked_at'], self::CACHE_KEY, [], self::CHECK_INTERVAL);

            return $this->result = [
                'checked_at' => $this->result['checked_at'],
                'error' => (string) __(
                    'The %1 folder is not writable, so the security patches can\'t be checked.',
                    'var/swissup/core'
                ),
                'unsupported' => true,
                'patches' => [],
            ];
        }

        try {
            $this->result['patches'] = $this->execute();
        } catch (\DomainException $e) {
            // the tool can't check git installations or run on restricted hosts
            $this->result['error'] = $e->getMessage();
            $this->result['unsupported'] = true;
        } catch (\Exception $e) {
            $this->result['error'] = $e->getMessage();
        }

        $this->save($this->result);

        return $this->result;
    }

    /**
     * An unwritable var folder shouldn't break the admin pages
     */
    private function save(array $data): bool
    {
        try {
            $this->storage->save(json_encode($data), self::STORAGE_KEY);
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage());
            return false;
        }

        return true;
    }

    /**
     * @return array|null
     */
    public function getStored()
    {
        $data = json_decode((string) $this->storage->load(self::STORAGE_KEY), true);

        // a broken file shouldn't break the badge and the grid
        if (!is_array($data)
            || !isset($data['checked_at'], $data['patches'])
            || !is_int($data['checked_at'])
            || !is_array($data['patches'])
            || !array_key_exists('error', $data)
            || !(is_string($data['error']) || $data['error'] === null)
        ) {
            return null;
        }

        $data['patches'] = array_filter($data['patches'], 'is_string');

        return $data;
    }

    public function isCheckRequired(): bool
    {
        if ($this->cache->load(self::CACHE_KEY)) {
            return false;
        }

        $data = $this->getStored();

        if (!$data) {
            return true;
        }

        if ($data['checked_at'] < time() - self::CHECK_INTERVAL) {
            return true;
        }

        // the tool is updated along with the patches
        return $this->isToolInstalled()
            && filemtime(BP . '/' . self::TOOL_PATH) >= $data['checked_at'];
    }

    public function isToolInstalled(): bool
    {
        return is_file(BP . '/' . self::TOOL_PATH);
    }

    public function getCount($data): int
    {
        if (!$data || !empty($data['unsupported']) || !empty($data['running'])) {
            return 0;
        }

        if ($data['error']) {
            return 1;
        }

        return count(array_keys($data['patches'], 'missing', true));
    }

    /**
     * @return array Patch statuses keyed by patch id: not applied first
     * @throws \RuntimeException
     * @throws \DomainException when the installation can't be checked
     */
    private function execute()
    {
        $tool = BP . '/' . self::TOOL_PATH;

        if (!$this->isToolInstalled()) {
            throw new \RuntimeException(
                (string) __('%1 tool is not installed.', self::TOOL_PATH)
            );
        }

        // a hosting restriction, the badge shouldn't nag about what can't be fixed
        if (!function_exists('proc_open')) {
            throw new \DomainException((string) __(
                '%1 tool can\'t run: the proc_open function is disabled on this server.',
                self::TOOL_PATH
            ));
        }

        $binaries = $this->getPhpBinaries();
        foreach ($binaries as $php) {
            $process = new Process([$php, $tool, '--root=' . BP, '--format=json'], BP);
            $process->setTimeout(10);

            try {
                $process->run();
            } catch (ProcessRuntimeException $e) {
                if ($e instanceof ProcessTimedOutException || $php === end($binaries)) {
                    throw $e;
                }

                continue;
            }

            if ($process->getExitCode() !== 127) {
                break;
            }
        }

        $data = json_decode($process->getOutput(), true);

        if (!is_array($data)) {
            $output = trim($process->getErrorOutput() ?: $process->getOutput());

            throw new \RuntimeException((string) __(
                '%1 tool failed to run: %2',
                self::TOOL_PATH,
                $output ?: __('exit code %1', $process->getExitCode())
            ));
        }

        if (($data['base_version'] ?? 'unknown') === 'unknown') {
            throw new \DomainException((string) __(
                '%1 tool failed to check the installation: %2',
                self::TOOL_PATH,
                implode(' ', $data['warnings'] ?? [])
            ));
        }

        return array_fill_keys($data['missing_patches'] ?? [], 'missing')
            + array_fill_keys($data['unknown_patches'] ?? [], 'unknown')
            + array_fill_keys($data['applied_patches'] ?? [], 'applied');
    }

    /**
     * The FPM process knows only its own bin dir; a PATH lookup may find another PHP version
     */
    private function getPhpBinaries(): array
    {
        $binaries = PHP_SAPI === 'cli' ? [] : [
            PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            PHP_BINDIR . '/php',
        ];

        try {
            $binaries[] = (new PhpExecutableFinder())->find(false) ?: 'php';
        } catch (\Exception $e) {
            // open_basedir restriction warning, turned into exception by magento
            $binaries[] = 'php';
        }

        return array_unique($binaries);
    }
}
