<?php

namespace App\Http\Controllers\Staff;

use App\Models\ServiceZip;
use App\Plans\ZipFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** The ZIP service area: a ZIP must be listed and on before a line can be activated there. */
class ServiceAreaController
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $upload = null;
        $token = (string) $request->query('upload', '');
        if (preg_match('/^[a-f0-9]{32}$/', $token) && is_file($path = self::path($token))) {
            $f = ZipFile::read($path);
            $off = $request->boolean('off_missing');
            $upload = ['token' => $token, 'name' => (string) session('zip-upload-name.'.$token, 'the file'), 'error' => $f['error'], 'states' => $f['states'],
                'has_active' => $f['has_active'], 'off_missing' => $off] + ($f['error'] ? [] : ['preview' => ZipFile::preview($f, $off)]);
        }

        return view('staff.service-area', [
            'upload' => $upload,
            'q' => $q,
            'zips' => $q === '' ? collect() : ServiceZip::where('zip', 'like', $q.'%')->orWhere('city', 'like', $q.'%')
                ->orWhere('state', strtoupper($q))->orderBy('zip')->limit(100)->get(),
            'byState' => ServiceZip::selectRaw('state, count(*) as n, sum(case when active then 1 else 0 end) as on_n')->groupBy('state')->orderBy('state')->get(),
            'total' => ServiceZip::count(),
        ]);
    }

    /** Upload the footprint file (owner, Dec 10 2026: through the BSS, not a file manager): kept until applied, then shown as a preview. */
    public function upload(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480', 'extensions:csv,txt,tsv,xlsx']], ['file.extensions' => 'Upload the Excel (.xlsx) or CSV file.',
            'file.uploaded' => 'The file did not reach the BSS: it is larger than the server allows ('.ini_get('upload_max_filesize').' per file). Raise upload_max_filesize and post_max_size for the BSS site.']);
        $token = bin2hex(random_bytes(16));
        @mkdir(dirname(self::path($token)), 0750, true);
        $request->file('file')->move(dirname(self::path($token)), basename(self::path($token)));
        session(['zip-upload-name.'.$token => mb_substr((string) $request->file('file')->getClientOriginalName(), 0, 120)]);

        return redirect()->route('staff.service-area', ['upload' => $token, 'off_missing' => $request->boolean('off_missing') ? 1 : null]);
    }

    public function apply(Request $request): RedirectResponse
    {
        $d = $request->validate(['upload' => ['required', 'regex:/^[a-f0-9]{32}$/'], 'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $path = self::path($d['upload']);
        if (! is_file($path)) {
            return redirect()->route('staff.service-area')->withErrors(['file' => 'That upload is gone: upload the file again.']);
        }
        $f = ZipFile::read($path);
        if ($f['error']) {
            return redirect()->route('staff.service-area')->withErrors(['file' => $f['error']]);
        }
        @set_time_limit(300);
        $p = ZipFile::save($f, $request->boolean('off_missing'));
        @unlink($path);
        Log::warning('Service area loaded', $p + ['by' => $request->user()->email, 'reason' => $d['reason']]);

        return redirect()->route('staff.service-area')->with('ok', "Service area saved: {$p['new']} new ZIPs, {$p['existing']} updated"
            .($p['switched_off'] ? ", {$p['switched_off']} not in the file switched off" : '').($p['bad'] ? " ({$p['bad']} rows were not a ZIP and state)" : '').'.');
    }

    private static function path(string $token): string
    {
        return storage_path('app/zip-uploads/'.$token.'.csv');
    }

    public function toggle(Request $request, ServiceZip $zip): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $zip->update(['active' => ! $zip->active]);
        Log::warning('Service ZIP switched', ['zip' => $zip->zip, 'active' => $zip->active, 'by' => $request->user()->email, 'reason' => $request->input('reason')]);

        return back()->with('ok', "{$zip->zip} switched ".($zip->active ? 'on' : 'off').'.');
    }
}
