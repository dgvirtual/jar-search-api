<?php

namespace App\Controllers;

use App\Models\FormModel;
use App\Models\StatusModel;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The search page.
 */
class Search extends BaseController
{
    /**
     * Shows the search form with the legal form and legal status selectors
     * already filled in, so the browser does not have to fetch them.
     */
    public function index(): string|RedirectResponse
    {
        if (! $this->databaseExists()) {
            return redirect()->to(site_url('import.php'));
        }

        return view('search/index', [
            'forms'    => (new FormModel())->ordered(),
            'statuses' => (new StatusModel())->ordered(),
        ]);
    }
}
