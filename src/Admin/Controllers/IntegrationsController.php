<?php

namespace App\Admin\Controllers;

use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

/**
 * Admin → Settings → Integrations. The core only draws the page and the place for the blocks: every integration
 * plugin (a marketplace, a price aggregator ...) puts its own settings block into the slot "integrations_blocks".
 */
class IntegrationsController extends BaseController
{
    public function index()
    {
        $this->view('admin/settings/integrations', ['user' => Auth::user(), 'active_tab' => 'integrations']);
    }
}
