<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Artisan;

/** /run-migrate : runs "php artisan migrate --force" from the browser (business admin only) and shows the output. */
class RunMigrateController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        if (empty($user) || ! $user->hasRole('Admin#'.session('business.id', $user->business_id))) {
            abort(403, 'Unauthorized action.');
        }

        @set_time_limit(600);
        try {
            $code = Artisan::call('migrate', ['--force' => true]);
            $output = Artisan::output();
            $ok = $code === 0;
        } catch (\Throwable $e) {
            $ok = false;
            $output = $e->getMessage();
        }
        \Log::info('run-migrate by user '.$user->id.': '.($ok ? 'OK' : 'FAILED').' '.$output);

        $out = trim($output) === '' ? 'Nothing to migrate.' : $output;

        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><title>php artisan migrate</title></head>'
            .'<body style="font-family:Segoe UI,Arial,sans-serif;padding:24px;background:#f3f4f6">'
            .'<h2 style="margin:0 0 12px">php artisan migrate --force</h2>'
            .'<p style="font-weight:bold;color:'.($ok ? '#15803d' : '#dc2626').'">'.($ok ? 'Finished successfully' : 'Failed').'</p>'
            .'<pre style="background:#111827;color:#e5e7eb;padding:16px;border-radius:8px;white-space:pre-wrap">'.e($out).'</pre>'
            .'<p><a href="'.e(url('/home')).'">&larr; Back to dashboard</a></p></body></html>');
    }
}
