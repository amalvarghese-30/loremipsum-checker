<?php
/**
 * Scan Controller
 *
 * Handles starting, pausing, resuming, cancelling scans,
 * polling progress, and retrieving audit logs.
 */

namespace LoremChecker\Api;

use LoremChecker\Discovery\UrlNormalizer;
use LoremChecker\Repository\LogRepository;
use LoremChecker\Repository\ProjectRepository;
use LoremChecker\Repository\ScanRepository;
use LoremChecker\Repository\UrlRepository;
use PDO;

class ScanController
{
    private PDO               $db;
    private array             $config;
    private ProjectRepository $projectRepo;
    private ScanRepository    $scanRepo;
    private UrlRepository     $urlRepo;
    private LogRepository     $logRepo;

    public function __construct(PDO $db, array $config)
    {
        $this->db          = $db;
        $this->config      = $config;
        $this->projectRepo = new ProjectRepository($db);
        $this->scanRepo    = new ScanRepository($db);
        $this->urlRepo     = new UrlRepository($db);
        $this->logRepo     = new LogRepository($db);
    }

    /**
     * Start a new audit scan.
     */
    public function start(): void
    {
        $rawUrl = RequestValidator::validateWebsiteUrl($_POST['website_url'] ?? null);
        $projectName = trim($_POST['project_name'] ?? '');

        if ($projectName === '') {
            $host = parse_url($rawUrl, PHP_URL_HOST) ?: 'Website';
            $projectName = $host . ' Audit';
        }

        $normalizer = new UrlNormalizer();
        $normalizedUrl = $normalizer->normalize($rawUrl) ?: $rawUrl;

        // 1. Find or create project
        $projectId = $this->projectRepo->findOrCreate($projectName, $rawUrl, $normalizedUrl);

        // Normalize and safely bound max_response_size (default 10 MB = 10485760 bytes)
        $rawResponseSize = $_POST['max_response_size'] ?? $_POST['max_response_size_mb'] ?? null;
        $maxResponseSize = 10485760; // 10 MiB default
        if ($rawResponseSize !== null && is_numeric($rawResponseSize)) {
            $num = (float)$rawResponseSize;
            if ($num <= 0) {
                $maxResponseSize = 10485760;
            } elseif ($num <= 100) {
                // Supplied in Megabytes (e.g. 5, 10, 25, 50 MB)
                $maxResponseSize = (int)round($num * 1048576);
            } elseif ($num <= 102400) {
                // Supplied in Kilobytes (e.g. 5120 KB -> 5 MB)
                $maxResponseSize = (int)round($num * 1024);
            } else {
                // Supplied directly in Bytes
                $maxResponseSize = (int)round($num);
            }
            // Enforce safe boundary limits: 1 MiB (1048576 bytes) to 100 MiB (104857600 bytes)
            $maxResponseSize = max(1048576, min(104857600, $maxResponseSize));
        }

        // 2. Prepare scan settings snapshot from POST overrides
        // Discovery methods array parsing
        $discoveryMethods = null;
        if (isset($_POST['discovery_methods']) && is_array($_POST['discovery_methods'])) {
            $discoveryMethods = [];
            foreach ($_POST['discovery_methods'] as $dmKey => $dmVal) {
                $discoveryMethods[$dmKey] = ($dmVal === '1' || $dmVal === 'true' || $dmVal === true);
            }
        } else {
            // Also accept direct fields if submitted individually
            $discKeys = ['sitemap', 'robots_sitemap', 'rss_atom', 'html_sitemap', 'internal_crawler', 'wordpress_api', 'pagination'];
            $hasDiscKeys = false;
            $tempDisc = [];
            foreach ($discKeys as $dk) {
                if (isset($_POST["disc_{$dk}"])) {
                    $hasDiscKeys = true;
                    $tempDisc[$dk] = ($_POST["disc_{$dk}"] === '1' || $_POST["disc_{$dk}"] === 'true');
                }
            }
            if ($hasDiscKeys) {
                $discoveryMethods = $tempDisc;
            }
        }

        // Validate numerical bounds (supporting both canonical and frontend alias field names)
        $maxUrls = isset($_POST['max_urls']) && is_numeric($_POST['max_urls']) ? max(1, min(50000, (int)$_POST['max_urls'])) : null;
        $maxDepth = isset($_POST['max_depth']) && is_numeric($_POST['max_depth']) ? max(1, min(20, (int)$_POST['max_depth'])) : null;
        $concurrency = isset($_POST['concurrency']) && is_numeric($_POST['concurrency']) ? max(1, min(50, (int)$_POST['concurrency'])) : 1;
        $rawPerDomain = $_POST['per_domain_concurrency'] ?? $_POST['concurrency_per_domain'] ?? null;
        $perDomainConcurrency = ($rawPerDomain !== null && is_numeric($rawPerDomain)) ? max(1, min(20, (int)$rawPerDomain)) : 1;
        if (isset($_POST['request_delay']) && is_numeric($_POST['request_delay'])) {
            $requestDelay = max(0, min(60, (int)$_POST['request_delay']));
        } elseif (isset($_POST['request_delay_ms']) && is_numeric($_POST['request_delay_ms'])) {
            $requestDelay = max(0, min(60, (int)round(((float)$_POST['request_delay_ms']) / 1000)));
        } else {
            $requestDelay = 1;
        }
        $rawReqTimeout = $_POST['request_timeout'] ?? $_POST['request_timeout_sec'] ?? null;
        $requestTimeout = ($rawReqTimeout !== null && is_numeric($rawReqTimeout)) ? max(1, min(300, (int)$rawReqTimeout)) : null;
        $connectionTimeout = isset($_POST['connection_timeout']) && is_numeric($_POST['connection_timeout']) ? max(1, min(120, (int)$_POST['connection_timeout'])) : null;
        $maxRetries = isset($_POST['max_retries']) && is_numeric($_POST['max_retries']) ? max(0, min(10, (int)$_POST['max_retries'])) : null;
        $retryBaseDelay = isset($_POST['retry_base_delay']) && is_numeric($_POST['retry_base_delay']) ? max(1, min(60, (int)$_POST['retry_base_delay'])) : null;
        $maxRetryDelay = isset($_POST['max_retry_delay']) && is_numeric($_POST['max_retry_delay']) ? max(1, min(600, (int)$_POST['max_retry_delay'])) : null;
        $maxRedirects = isset($_POST['max_redirects']) && is_numeric($_POST['max_redirects']) ? max(0, min(30, (int)$_POST['max_redirects'])) : null;

        $scanSettings = [
            'use_sitemap'            => isset($_POST['use_sitemap']) ? (($_POST['use_sitemap'] === '1' || $_POST['use_sitemap'] === 'true' || $_POST['use_sitemap'] === 'auto')) : true,
            'max_urls'               => $maxUrls,
            'max_depth'              => $maxDepth,
            'concurrency'            => $concurrency,
            'per_domain_concurrency' => $perDomainConcurrency,
            'request_delay'          => $requestDelay,
            'request_timeout'        => $requestTimeout,
            'connection_timeout'     => $connectionTimeout,
            'max_retries'            => $maxRetries,
            'retry_base_delay'       => $retryBaseDelay,
            'max_retry_delay'        => $maxRetryDelay,
            'follow_redirects'       => isset($_POST['follow_redirects']) ? ($_POST['follow_redirects'] === '1' || $_POST['follow_redirects'] === 'true') : true,
            'max_redirects'          => $maxRedirects,
            'max_response_size'      => $maxResponseSize,
            'max_response_size_mb'   => round($maxResponseSize / 1048576, 1),
            'verify_ssl'             => isset($_POST['verify_ssl']) ? ($_POST['verify_ssl'] === '1' || $_POST['verify_ssl'] === 'true') : false,
            'js_rendering'           => isset($_POST['js_rendering']) ? ($_POST['js_rendering'] === '1' || $_POST['js_rendering'] === 'true') : false,
            'scan_javascript'        => isset($_POST['scan_javascript']) ? ($_POST['scan_javascript'] === '1' || $_POST['scan_javascript'] === 'true') : false,
            'scan_css'               => isset($_POST['scan_css']) ? ($_POST['scan_css'] === '1' || $_POST['scan_css'] === 'true') : false,
            'scan_json'              => isset($_POST['scan_json']) ? ($_POST['scan_json'] === '1' || $_POST['scan_json'] === 'true') : false,
            'discovery_methods'      => $discoveryMethods,
            'audit_modules'          => isset($_POST['audit_modules']) && is_array($_POST['audit_modules']) ? $_POST['audit_modules'] : null,
        ];

        // 3. Create scan record
        $scanId = $this->scanRepo->createScan($projectId, $scanSettings);
        $this->logRepo->log($scanId, $projectId, 'INFO', "Scan created for {$rawUrl} ({$projectName})", 'api');

        // 4. Launch background worker
        $workerStarted = $this->spawnWorker($scanId);

        Response::success([
            'project_id'     => (string)$projectId,
            'scan_id'        => $scanId,
            'status'         => 'initializing',
            'message'        => 'Scan initialized and worker dispatched',
            'worker_started' => $workerStarted,
        ]);
    }

    /**
     * Poll scan status and recent logs (called every 3s by frontend).
     */
    public function status(): void
    {
        $scan = null;
        if (!empty($_GET['scan_id']) && is_numeric($_GET['scan_id'])) {
            $scan = $this->scanRepo->getById((int)$_GET['scan_id']);
            if (!$scan) {
                Response::error('Scan not found.', 'NOT_FOUND', 404);
            }
            $projectId = (int)$scan['project_id'];
            $project = $this->projectRepo->getById($projectId);
        } else {
            $projectId = RequestValidator::validateId($_GET['project_id'] ?? $_GET['id'] ?? null, 'project_id');
            $project = $this->projectRepo->getById($projectId);
            if (!$project) {
                Response::error('Project not found.', 'NOT_FOUND', 404);
            }
            $scan = $this->scanRepo->getLatestByProjectId($projectId);
        }

        if (!$scan) {
            Response::success([
                'project' => [
                    'id'           => (string)$project['id'],
                    'project_name' => $project['project_name'],
                    'website_url'  => $project['website_url'],
                    'status'       => 'initializing',
                    'progress'     => [
                        'total_urls'        => 0,
                        'processed'         => 0,
                        'clean'             => 0,
                        'lorem_found'       => 0,
                        'lorem_pages'       => 0,
                        'lorem_occurrences' => 0,
                        'affected_pages'    => 0,
                        'total_findings'    => 0,
                        'errors'            => 0,
                        'percentage'        => 0,
                        'queue_counts'      => [],
                    ],
                    'results'      => [],
                ],
                'logs' => [],
            ]);
            return;
        }

        $scanId = (int)$scan['id'];
        $metrics = $this->scanRepo->getAuthoritativeMetrics($scanId);

        $totalUrls        = $metrics['discovered_count'];
        $processed        = $metrics['processed_count'];
        $percentage       = $totalUrls > 0 ? round(($processed / $totalUrls) * 100, 2) : 0;
        $cleanPages       = $metrics['clean_count'];
        $affectedPages    = $metrics['affected_page_count'];
        $errorPages       = $metrics['failed_count'];
        $loremFound       = $metrics['lorem_finding_count'];
        $loremPages       = $metrics['lorem_page_count'];
        $loremOccurrences = $metrics['lorem_occurrence_count'];
        $totalFindings    = $metrics['total_findings'];

        // Fetch recent logs
        $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 25;
        $dbLogs = $this->logRepo->getLogs($scanId, $limit);
        $formattedLogs = [];
        foreach ($dbLogs as $l) {
            $formattedLogs[] = [
                'timestamp' => $l['created_at'],
                'level'     => $l['log_level'],
                'message'   => $l['message'],
            ];
        }

        // Fetch live queue breakdown
        $queueCounts = $this->urlRepo->getCountsByStatus($scanId);

        // Fetch recent processed URLs for live activity stream
        $recentUrlsStmt = $this->db->prepare('
            SELECT id, requested_url, http_status, processing_status, audit_status, finding_count, duration_ms, completed_at
            FROM page_results
            WHERE scan_id = ?
            ORDER BY id DESC LIMIT 10
        ');
        $recentUrlsStmt->execute([$scanId]);
        $recentUrls = $recentUrlsStmt->fetchAll() ?: [];

        Response::success([
            'project' => [
                'id'             => (string)$project['id'],
                'scan_id'        => $scanId,
                'latest_scan_id' => $scanId,
                'scan_number'    => (int)($scan['scan_number'] ?? 1),
                'project_name'   => $project['project_name'],
                'website_url'    => $project['website_url'],
                'status'         => $scan['status'],
                'worker_pid'     => $scan['worker_pid'] ?? null,
                'started_at'     => $scan['started_at'] ?? null,
                'completed_at'   => $scan['completed_at'] ?? null,
                'created_at'     => $scan['created_at'],
                'updated_at'     => $scan['updated_at'],
                'settings'       => $scan['settings'] ?? [],
                'progress'       => [
                    'total_urls'        => $totalUrls,
                    'processed'         => $processed,
                    'clean'             => $cleanPages,
                    'lorem_found'       => $loremFound,
                    'lorem_pages'       => $loremPages,
                    'lorem_occurrences' => $loremOccurrences,
                    'affected_pages'    => $affectedPages,
                    'total_findings'    => $totalFindings,
                    'errors'            => $errorPages,
                    'percentage'        => $percentage,
                    'queue_counts'      => $queueCounts,
                ],
                'recent_urls'    => $recentUrls,
                'results'        => [],
            ],
            'logs' => $formattedLogs,
        ]);
    }

    public function scansList(): void
    {
        $projectId = isset($_GET['project_id']) && is_numeric($_GET['project_id']) ? (int)$_GET['project_id'] : null;
        $sql = '
            SELECT s.*, p.project_name, p.website_url
            FROM scans s
            JOIN projects p ON s.project_id = p.id
            WHERE p.deleted_at IS NULL
        ';
        $params = [];
        if ($projectId) {
            $sql .= ' AND s.project_id = ?';
            $params[] = $projectId;
        }
        $sql .= ' ORDER BY s.id DESC LIMIT 100';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $scans = $stmt->fetchAll() ?: [];

        foreach ($scans as &$s) {
            $sId = (int)$s['id'];
            $chk = $this->db->prepare('
                SELECT 
                    COUNT(*) as lorem_findings,
                    COALESCE(SUM(COALESCE(f.occurrences, 1)), 0) as lorem_occurrences,
                    COUNT(DISTINCT f.page_result_id) as lorem_pages
                FROM findings f
                INNER JOIN (
                    SELECT MAX(id) as canonical_id
                    FROM page_results
                    WHERE scan_id = ?
                    GROUP BY CASE WHEN discovered_url_id IS NOT NULL THEN discovered_url_id ELSE id END
                ) cp ON f.page_result_id = cp.canonical_id
                WHERE f.scan_id = ?
                  AND f.detection_category = "lorem_ipsum"
                  AND f.resource_id IS NULL
            ');
            $chk->execute([$sId, $sId]);
            $sData = $chk->fetch(PDO::FETCH_ASSOC) ?: [];

            $s['lorem_finding_count']    = (int)($sData['lorem_findings'] ?? 0);
            $s['lorem_occurrence_count'] = (int)($sData['lorem_occurrences'] ?? 0);
            $s['lorem_page_count']       = (int)($sData['lorem_pages'] ?? 0);

            // Total findings
            $tot = $this->db->prepare('
                SELECT COUNT(*)
                FROM findings f
                LEFT JOIN (
                    SELECT MAX(id) as canonical_id
                    FROM page_results
                    WHERE scan_id = ?
                    GROUP BY CASE WHEN discovered_url_id IS NOT NULL THEN discovered_url_id ELSE id END
                ) cp ON f.page_result_id = cp.canonical_id
                WHERE f.scan_id = ?
                  AND (f.resource_id IS NOT NULL OR cp.canonical_id IS NOT NULL)
            ');
            $tot->execute([$sId, $sId]);
            $s['total_findings'] = (int)$tot->fetchColumn();
            if ($s['total_findings'] === 0) {
                $s['affected_page_count'] = 0;
            }
        }
        unset($s);

        Response::success(['scans' => $scans]);
    }

    public function pause(): void
    {
        $projectId = RequestValidator::validateId($_POST['project_id'] ?? $_GET['project_id'] ?? null, 'project_id');
        $scan = $this->scanRepo->getLatestByProjectId($projectId);

        if (!$scan) {
            Response::error('No scan found for this project.', 'NOT_FOUND', 404);
        }

        $scanId = (int)$scan['id'];
        if (in_array($scan['status'], ['completed', 'failed', 'paused', 'pause_requested', 'cancelled', 'cancel_requested'], true)) {
            Response::error('Scan cannot be paused in its current state (' . $scan['status'] . ').');
        }

        $this->scanRepo->updateStatus($scanId, 'pause_requested');
        $this->logRepo->log($scanId, $projectId, 'WARNING', 'Pause requested by user', 'api');

        Response::success(['message' => 'Pause signal issued to worker']);
    }

    public function resume(): void
    {
        $projectId = RequestValidator::validateId($_POST['project_id'] ?? $_GET['project_id'] ?? null, 'project_id');
        $scan = $this->scanRepo->getLatestByProjectId($projectId);

        if (!$scan) {
            Response::error('No scan found for this project.', 'NOT_FOUND', 404);
        }

        $scanId = (int)$scan['id'];
        if ($scan['status'] !== 'paused' && $scan['status'] !== 'interrupted' && $scan['status'] !== 'pause_requested') {
            Response::error('Scan is not currently paused or interrupted.');
        }

        // Release stale PID lock before dispatching
        $this->scanRepo->updateHeartbeat($scanId, null);
        $this->scanRepo->updateStatus($scanId, 'scanning');
        $this->logRepo->log($scanId, $projectId, 'SUCCESS', 'Scan resumed by user', 'api');

        // Restart worker
        $started = $this->spawnWorker($scanId);

        Response::success(['message' => 'Scan resumed', 'worker_started' => $started]);
    }

    public function cancel(): void
    {
        $projectId = RequestValidator::validateId($_POST['project_id'] ?? $_GET['project_id'] ?? null, 'project_id');
        $scan = $this->scanRepo->getLatestByProjectId($projectId);

        if (!$scan) {
            Response::error('No scan found for this project.', 'NOT_FOUND', 404);
        }

        $scanId = (int)$scan['id'];
        if (in_array($scan['status'], ['completed', 'failed', 'cancelled'], true)) {
            Response::error('Scan is already in terminal state (' . $scan['status'] . ').');
        }

        // Mark cancel_requested first so any running worker loop sees it immediately
        $this->scanRepo->updateStatus($scanId, 'cancel_requested');

        // Cleanly terminate worker PID if running locally and known
        if (!empty($scan['worker_pid'])) {
            $pid = (int)$scan['worker_pid'];
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                @exec("taskkill /F /PID {$pid} 2>nul");
            } else {
                @exec("kill -TERM {$pid} 2>/dev/null");
            }
        }

        // Reset any in-flight 'processing' URLs back to 'pending' and clear worker PID
        $this->urlRepo->resetProcessingToPending($scanId);
        $this->scanRepo->updateHeartbeat($scanId, null);

        // Finalize status as 'cancelled' with completed_at timestamp and reconcile partial counts
        try {
            $this->scanRepo->reconcileCounters($scanId, true);
        } catch (\Throwable $e) {
            // Non-fatal: still mark cancelled
        }

        $this->scanRepo->markCancelled($scanId);
        $this->logRepo->log($scanId, $projectId, 'WARNING', 'Scan cancelled by user', 'api');

        Response::success(['message' => 'Scan cancelled successfully', 'status' => 'cancelled']);
    }

    public function logs(): void
    {
        $projectId = RequestValidator::validateId($_GET['project_id'] ?? null, 'project_id');
        $scan = $this->scanRepo->getLatestByProjectId($projectId);

        if (!$scan) {
            Response::success(['logs' => []]);
            return;
        }

        $limit = isset($_GET['limit']) ? min(200, max(1, (int)$_GET['limit'])) : 50;
        $dbLogs = $this->logRepo->getLogs((int)$scan['id'], $limit);

        $formatted = [];
        foreach ($dbLogs as $l) {
            $formatted[] = [
                'timestamp' => $l['created_at'],
                'level'     => $l['log_level'],
                'message'   => $l['message'],
            ];
        }

        Response::success(['logs' => $formatted]);
    }

    private function spawnWorker(int $scanId): bool
    {
        $phpBinary = $this->config['worker']['php_binary']
            ?? (getenv('PHP_CLI_BINARY') ?: (PHP_SAPI === 'cli' ? PHP_BINARY : (is_executable('/usr/bin/php') ? '/usr/bin/php' : PHP_BINARY)));
        if (str_contains((string)$phpBinary, 'php-fpm') && is_executable('/usr/bin/php')) {
            $phpBinary = '/usr/bin/php';
        }
        $workerScript = $this->config['worker']['script'] ?? (dirname(__DIR__, 2) . '/worker.php');

        if (!file_exists($workerScript)) {
            return false;
        }

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

        if ($isWindows) {
            // Windows background execution
            $cmd = sprintf('start /B "" %s %s %d', escapeshellarg($phpBinary), escapeshellarg($workerScript), $scanId);
            @pclose(@popen($cmd, 'r'));
            return true;
        }

        // Linux/Unix background execution with nohup
        $logFile = dirname(__DIR__, 2) . "/data/logs/scan_{$scanId}_worker.log";
        $cmd = sprintf(
            'nohup %s %s %d > %s 2>&1 &',
            escapeshellcmd($phpBinary),
            escapeshellarg($workerScript),
            $scanId,
            escapeshellarg($logFile)
        );

        @exec($cmd, $out, $ret);
        return $ret === 0;
    }
}
