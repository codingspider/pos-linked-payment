<?php

namespace Modules\LinkPayment\Http\Controllers;

use App\System;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;

/**
 * Lets Ultimate POS' "Manage Modules" page install / uninstall this module.
 * (Running `php artisan migrate` installs it as well.)
 */
class InstallController extends Controller
{
    public function index()
    {
        if (! auth()->user()->can('superadmin')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            Artisan::call('module:migrate', ['module' => 'LinkPayment', '--force' => true]);
            if (empty(System::getProperty('linkpayment_version'))) {
                System::addProperty('linkpayment_version', config('linkpayment.module_version'));
            }
            $output = ['success' => 1, 'msg' => 'Link Payment module installed successfully'];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => 0, 'msg' => $e->getMessage()];
        }

        return redirect()
            ->action([\App\Http\Controllers\Install\ModulesController::class, 'index'])
            ->with('status', $output);
    }

    public function update()
    {
        return $this->index();
    }

    public function uninstall()
    {
        if (! auth()->user()->can('superadmin')) {
            abort(403, 'Unauthorized action.');
        }
        // Keeps the transaction_links table and existing links; only disables the hooks/UI.
        System::removeProperty('linkpayment_version');

        return redirect()->back()->with(['status' => ['success' => true, 'msg' => __('lang_v1.success')]]);
    }
}
