<?php

namespace App\Http\Controllers\Staff;

use App\Inventory\Iccid;
use App\Inventory\SimImporter;
use App\Models\Sim;
use App\Models\SimBatch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * SIM inventory: totals, batches, search, and importing an aggregator's file (dry run first, then import).
 * The uploaded file holds SIM codes: it is kept privately only between the dry run and the import, then deleted
 * (files left behind are deleted after a day by the scheduler).
 */
class InventoryController
{
    public const UPLOAD_DIR = 'imports';

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $found = null;
        if ($q !== '') {
            $forms = Iccid::candidates($q);
            $found = $forms ? Sim::with('batch')->whereIn('iccid', $forms)->first() : null;
        }

        return view('staff.inventory.index', [
            'totals' => Sim::query()->selectRaw('supplier, type, status, count(*) as n')->groupBy('supplier', 'type', 'status')
                ->orderBy('supplier')->orderBy('type')->get(),
            'batches' => SimBatch::orderByDesc('id')->limit(30)->get(),
            'q' => $q,
            'found' => $found,
        ]);
    }

    public function importForm(): View
    {
        return view('staff.inventory.import', ['suppliers' => array_keys(config('suppliers'))]);
    }

    public function check(Request $request, SimImporter $importer): View|RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:20480', 'mimes:csv,txt,tsv'],
            'supplier' => ['required', 'in:'.implode(',', array_keys(config('suppliers')))],
            'type' => ['required', 'in:physical,esim'],
        ]);

        $name = Str::uuid().'.txt';
        $request->file('file')->storeAs(self::UPLOAD_DIR, $name, 'local');
        $path = Storage::disk('local')->path(self::UPLOAD_DIR.'/'.$name);

        try {
            $report = $importer->check($path, $data['supplier'], $data['type']);
        } catch (Throwable $e) {
            Storage::disk('local')->delete(self::UPLOAD_DIR.'/'.$name);

            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        $request->session()->put('staff.import', [
            'file' => $name, 'original' => $request->file('file')->getClientOriginalName(),
            'supplier' => $data['supplier'], 'type' => $data['type'],
        ]);

        return view('staff.inventory.check', ['report' => $report, 'import' => $request->session()->get('staff.import')]);
    }

    public function apply(Request $request, SimImporter $importer): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:100']]);
        $import = $request->session()->pull('staff.import');
        if ($import === null || ! Storage::disk('local')->exists(self::UPLOAD_DIR.'/'.$import['file'])) {
            return redirect()->route('staff.inventory.import')->withErrors(['file' => 'Upload the file again.']);
        }

        $path = Storage::disk('local')->path(self::UPLOAD_DIR.'/'.$import['file']);
        try {
            $report = $importer->import($path, $import['supplier'], $import['type'], $data['reference'],
                $request->user()->name.' <'.$request->user()->email.'>');
        } finally {
            Storage::disk('local')->delete(self::UPLOAD_DIR.'/'.$import['file']);
        }

        SimBatch::whereKey($report->batchId)->update(['file_name' => mb_substr($import['original'], 0, 255)]);

        return redirect()->route('staff.inventory')->with('ok',
            count($report->toAdd).' SIMs added (batch '.$report->batchId.', '.$data['reference'].').');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $import = $request->session()->pull('staff.import');
        if ($import !== null) {
            Storage::disk('local')->delete(self::UPLOAD_DIR.'/'.$import['file']);
        }

        return redirect()->route('staff.inventory.import')->with('ok', 'Import cancelled; the uploaded file was deleted.');
    }
}
