<?php

namespace Modules\TransactionHistory\Http\Controllers;

use App\System;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;

class InstallController extends Controller
{
    public function index()
    {
        if (! auth()->user()->can('superadmin')) {
            abort(403, 'Unauthorized action.');
        }
        try {
            Artisan::call('module:migrate', ['module' => 'TransactionHistory', '--force' => true]);
            if (empty(System::getProperty('transactionhistory_version'))) {
                System::addProperty('transactionhistory_version', config('transactionhistory.module_version'));
                System::addProperty('transactionhistory_installed_at', date('Y-m-d H:i:s'));
            }
            $output = ['success' => 1, 'msg' => 'Transaction History module installed successfully'];
        } catch (\Exception $e) {
            $output = ['success' => 0, 'msg' => $e->getMessage()];
        }

        return redirect()->action([\App\Http\Controllers\Install\ModulesController::class, 'index'])->with('status', $output);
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
        System::removeProperty('transactionhistory_version');

        return redirect()->back()->with(['status' => ['success' => true, 'msg' => __('lang_v1.success')]]);
    }
}
