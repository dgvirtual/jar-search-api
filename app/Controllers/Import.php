<?php

namespace App\Controllers;

use App\Models\SettingModel;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * First-run page: creates the database and imports the open data.
 *
 * The heavy lifting happens in the `jar:init` spark command, which is started
 * in the background; the page polls its progress.
 */
class Import extends BaseController
{
    public function index(): string|RedirectResponse
    {
        if ($this->databaseExists()) {
            return redirect()->to(base_url('/'));
        }

        return view('import/index');
    }

    /**
     * JSON endpoints used by the import page (`import-api.php`).
     */
    public function api(): ResponseInterface
    {
        $action = $this->request->getGet('action');

        if ($action === 'start' && ! $this->databaseExists()) {
            $this->startInitialisation();

            return $this->response->setJSON(['status' => 'OK']);
        }

        if ($action === 'progress') {
            return $this->response->setJSON($this->progress());
        }

        return $this->response->setBody('Wrong parameters, or DB already exists');
    }

    /**
     * Progress of the background import, as stored in the settings table.
     *
     * @return array{progress: int, next: int, current: string}
     */
    private function progress(): array
    {
        $unknown = ['progress' => 0, 'next' => 3, 'current' => 'Pradedama...'];

        if (! $this->databaseExists()) {
            return $unknown;
        }

        $settings = new SettingModel();
        if (! $settings->db->tableExists('settings')) {
            return $unknown;
        }

        $stored = $settings->getSetting('import_progress');
        if (! is_string($stored) || ! str_contains($stored, '|')) {
            return $unknown;
        }

        [$progress, $next, $current] = explode('|', $stored, 3);

        return [
            'progress' => (int) $progress,
            'next'     => (int) $next,
            'current'  => $current,
        ];
    }

    /**
     * Starts the database initialisation in the background.
     */
    private function startInitialisation(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOTPATH . 'spark') . ' jar:init';

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            pclose(popen('start /B ' . $command . ' > NUL 2>&1', 'r'));

            return;
        }

        exec($command . ' > /dev/null 2>&1 &');
    }
}
