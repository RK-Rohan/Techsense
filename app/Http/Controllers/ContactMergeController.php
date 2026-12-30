<?php

namespace App\Http\Controllers;

use App\Contact;
use App\Services\ContactMergeService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactMergeController extends Controller
{
    public function index(Request $request)
    {
        abort_unless((auth()->user()->can('customer.update') || auth()->user()->can('supplier.update')) && auth()->user()->can('accounting.manage_accounts'), 403);
        $businessId = $request->session()->get('user.business_id');
        $type = $request->input('type', 'customer');
        abort_unless(in_array($type, ['customer', 'supplier'], true), 422);
        abort_unless(auth()->user()->can($type.'.update'), 403);
        $contacts = Contact::where('business_id', $businessId)->whereIn('type', [$type, 'both'])
            ->orderBy('supplier_business_name')->orderBy('contact_id')->get();
        return view('contact.merge', ['contacts' => $contacts, 'type' => $type, 'preview' => null, 'previewHash' => null]);
    }

    public function preview(Request $request, ContactMergeService $service)
    {
        $data = $request->validate([
            'target_id' => 'required|integer',
            'source_ids' => 'required|array|min:1',
            'source_ids.*' => 'required|integer|distinct',
            'type' => 'required|in:customer,supplier',
        ]);
        $businessId = $request->session()->get('user.business_id');
        $target = Contact::where('business_id', $businessId)->findOrFail($data['target_id']);
        $sources = Contact::where('business_id', $businessId)->whereIn('id', $data['source_ids'])->get();
        $this->authorizeMerge($target, $sources, true);
        $preview = $service->preview($businessId, $target->id, $data['source_ids']);
        $previewHash = hash('sha256', json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $contacts = Contact::where('business_id', $businessId)->whereIn('type', [$data['type'], 'both'])
            ->orderBy('supplier_business_name')->orderBy('contact_id')->get();
        return view('contact.merge', ['contacts' => $contacts, 'type' => $data['type'], 'preview' => $preview, 'previewHash' => $previewHash]);
    }

    public function merge(Request $request, ContactMergeService $service)
    {
        $data = $request->validate([
            'target_id' => 'required|integer',
            'source_ids' => 'required|array|min:1',
            'source_ids.*' => 'required|integer|distinct',
            'type' => 'required|in:customer,supplier',
            'preview_hash' => 'required|string|size:64',
            'confirm_contact_code' => 'required|string|max:50',
        ]);
        $businessId = $request->session()->get('user.business_id');
        $target = Contact::where('business_id', $businessId)->findOrFail($data['target_id']);
        abort_unless(trim((string) $data['confirm_contact_code']) === trim((string) $target->contact_id), 422, 'Confirmation code does not match the target contact.');
        $sources = Contact::where('business_id', $businessId)->whereIn('id', $data['source_ids'])->get();
        $this->authorizeMerge($target, $sources, true);
        $preview = $service->preview($businessId, $target->id, $data['source_ids']);
        $currentHash = hash('sha256', json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        if (! hash_equals($currentHash, $data['preview_hash'])) {
            throw ValidationException::withMessages(['preview_hash' => 'The merge preview is stale. Review the updated counts and preview again.']);
        }
        $result = $service->merge($businessId, $target->id, $data['source_ids'], auth()->id());
        return redirect()->route('contacts.merge', ['type' => $data['type']])->with('merge_result', [
            'audit_id' => $result['audit_id'], 'target' => $result['after']['target'],
            'before' => $result['before'], 'after' => $result['after'],
        ]);
    }

    public function backup(Request $request, $id)
    {
        abort_unless(auth()->user()->can('accounting.manage_accounts'), 403);
        $audit = DB::table('contact_merge_audits')->where('business_id', $request->session()->get('user.business_id'))->find($id);
        abort_unless($audit, 404);
        return response()->json(json_decode($audit->payload, true), 200, [
            'Content-Disposition' => 'attachment; filename="contact-merge-rollback-'.$audit->id.'.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function authorizeMerge(Contact $target, $sources, $needsLedgerPermission)
    {
        $types = collect(array_merge([$target->type], $sources->pluck('type')->all()))
            ->flatMap(function ($type) { return preg_split('/[^a-z]+/i', strtolower((string) $type)); })
            ->unique();
        if ($types->contains('customer')) abort_unless(auth()->user()->can('customer.update'), 403);
        if ($types->contains('supplier')) abort_unless(auth()->user()->can('supplier.update'), 403);
        if ($needsLedgerPermission) abort_unless(auth()->user()->can('accounting.manage_accounts'), 403);
    }
}
