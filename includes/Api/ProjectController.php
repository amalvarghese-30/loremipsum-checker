<?php
/**
 * Project Controller
 *
 * Handles project listing, creation, details, and deletion.
 * Provides backwards-compatible responses so index.html works seamlessly.
 */

namespace LoremChecker\Api;

use LoremChecker\Discovery\UrlNormalizer;
use LoremChecker\Repository\ProjectRepository;
use LoremChecker\Repository\ScanRepository;
use PDO;

class ProjectController
{
    private PDO               $db;
    private ProjectRepository $projectRepo;
    private ScanRepository    $scanRepo;

    public function __construct(PDO $db)
    {
        $this->db          = $db;
        $this->projectRepo = new ProjectRepository($db);
        $this->scanRepo    = new ScanRepository($db);
    }

    public function list(): void
    {
        $rows = $this->projectRepo->listProjects(false);
        $projects = [];

        foreach ($rows as $r) {
            $latestScanId = !empty($r['latest_scan_id']) ? (int)$r['latest_scan_id'] : null;

            if ($latestScanId) {
                $metrics = $this->scanRepo->getAuthoritativeMetrics($latestScanId);
                $totalUrls        = $metrics['discovered_count'];
                $processed        = $metrics['processed_count'];
                $percentage       = $totalUrls > 0 ? round(($processed / $totalUrls) * 100, 2) : 0;
                $cleanPages       = $metrics['clean_count'];
                $affectedPages    = $metrics['affected_page_count'];
                $errorPages       = $metrics['failed_count'];
                $loremFindings    = $metrics['lorem_finding_count'];
                $loremPages       = $metrics['lorem_page_count'];
                $loremOccurrences = $metrics['lorem_occurrence_count'];
                $totalFindings    = $metrics['total_findings'];
            } else {
                $totalUrls        = (int)($r['discovered_count'] ?? 0);
                $processed        = (int)($r['processed_count'] ?? 0);
                $percentage       = $totalUrls > 0 ? round(($processed / $totalUrls) * 100, 2) : 0;
                $cleanPages       = (int)($r['clean_count'] ?? 0);
                $affectedPages    = (int)($r['affected_page_count'] ?? 0);
                $errorPages       = (int)($r['failed_count'] ?? 0);
                $loremFindings    = 0;
                $loremPages       = 0;
                $loremOccurrences = 0;
                $totalFindings    = 0;
            }

            // Maintain exact structure expected by index.html loadProjects()
            $projects[] = [
                'id'                 => (string)$r['id'],
                'project_name'       => $r['project_name'],
                'website_url'        => $r['website_url'],
                'status'             => $r['latest_scan_status'] ?? 'initializing',
                'created_at'         => $r['created_at'],
                'updated_at'         => $r['updated_at'],
                'latest_scan_at'     => $r['latest_scan_at'] ?? $r['updated_at'],
                'latest_scan_number' => !empty($r['latest_scan_number']) ? (int)$r['latest_scan_number'] : 1,
                'scan_count'         => !empty($r['scan_count']) ? (int)$r['scan_count'] : ($latestScanId ? 1 : 0),
                'progress'           => [
                    'total_urls'        => $totalUrls,
                    'processed'         => $processed,
                    'clean'             => $cleanPages,
                    'lorem_found'       => $loremFindings,
                    'lorem_pages'       => $loremPages,
                    'lorem_occurrences' => $loremOccurrences,
                    'affected_pages'    => $affectedPages,
                    'total_findings'    => $totalFindings,
                    'errors'            => $errorPages,
                    'percentage'        => $percentage,
                ],
                'latest_scan_id' => $latestScanId,
            ];
        }

        Response::success(['projects' => $projects]);
    }

    public function getDetails(): void
    {
        $id = RequestValidator::validateId($_GET['project_id'] ?? $_GET['id'] ?? null, 'project_id');
        $project = $this->projectRepo->getById($id);

        if (!$project) {
            Response::error('Project not found.', 'NOT_FOUND', 404);
        }

        $scans = $this->scanRepo->listByProjectId($id);
        $project['scans'] = $scans;

        Response::success(['project' => $project]);
    }

    public function delete(): void
    {
        $id = RequestValidator::validateId($_POST['project_id'] ?? $_GET['project_id'] ?? null, 'project_id');
        $project = $this->projectRepo->getById($id);

        if (!$project) {
            Response::error('Project not found.', 'NOT_FOUND', 404);
        }

        // Cancel any active scans for this project and terminate their workers
        $activeScans = $this->scanRepo->listByProjectId($id);
        foreach ($activeScans as $s) {
            if (in_array($s['status'], ['initializing', 'discovering', 'scanning', 'pause_requested'])) {
                $this->scanRepo->updateStatus((int)$s['id'], 'cancelled');
                if (!empty($s['worker_pid'])) {
                    $pid = (int)$s['worker_pid'];
                    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                        @exec("taskkill /F /PID {$pid} 2>nul");
                    } else {
                        @exec("kill -TERM {$pid} 2>/dev/null");
                    }
                }
            }
        }

        $this->projectRepo->softDelete($id);
        Response::success(['message' => 'Project deleted successfully']);
    }
}
