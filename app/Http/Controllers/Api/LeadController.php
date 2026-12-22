<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Faq;
use Illuminate\Http\Request;

class LeadController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    public function store(Request $request)
    {
        $type = $request->input('type', $request->input('source') === 'chat_faq' || !$request->has('source') ? 'question' : 'request');
        $request->merge(['type' => $type]);

        $validated = $request->validate([
            'type'     => 'required|string|in:question,request',
            'phone'    => 'required|string|max:50',
            'question' => 'required_if:type,question|nullable|string|max:2000',
            'email'    => 'nullable|email|max:100',
            'name'     => 'nullable|string|max:100',
            'context'  => 'nullable|string|max:255',
            'source'   => 'nullable|string|max:50',
            'consent'  => 'required_if:type,request|accepted_if:type,request',
        ], [
            'consent.required_if' => 'Необходимо согласие на сбор и обработку персональных данных',
            'consent.accepted_if' => 'Необходимо согласие на сбор и обработку персональных данных',
            'phone.required'      => 'Укажите телефон для связи',
        ]);

        $lead = Lead::create([
            'type'       => $validated['type'],
            'name'       => $validated['name'] ?? null,
            'phone'      => $validated['phone'],
            'email'      => $validated['email'] ?? null,
            'question'   => $validated['question'] ?? null,
            'context'    => $validated['context'] ?? null,
            'source'     => $validated['source'] ?? ($validated['type'] === 'question' ? 'chat_faq' : 'site_form'),
            'consent_at' => $request->boolean('consent') ? now() : null,
            'status'     => 'new',
        ]);

        \App\Events\LeadSubmitted::dispatch($lead);

        return response()->json([
            'message' => 'Заявка принята. Наш менеджер свяжется с вами!',
            'lead'    => $lead,
        ], 201);
    }

    public function index(Request $request)
    {
        $query = Lead::with('faq:id,question')
            ->when($request->query('type'), fn ($q, $type) => $q->where('type', $type))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('source'), fn ($q, $source) => $q->where('source', $source))
            ->when($request->filled('is_faq_added'), fn ($q) => $q->where('is_faq_added', $request->boolean('is_faq_added')))
            ->when($request->query('start_date'), fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->query('end_date'), fn ($q, $date) => $q->whereDate('created_at', '<=', $date));

        $this->applySearch($query, $request->query('search'), ['phone', 'email', 'name', 'question', 'notes', 'context']);
        $leads = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request, 20));

        $counts = Lead::query()
            ->selectRaw('type, status, COUNT(*) as total')
            ->groupBy('type', 'status')
            ->get()
            ->groupBy('type')
            ->map(fn ($rows) => ['all' => $rows->sum('total')] + $rows->pluck('total', 'status')->map(fn ($v) => (int) $v)->all());

        return response()->json(array_merge($leads->toArray(), ['counts' => $counts]));
    }

    /**
     * Admin: Display the specified lead.
     */
    public function show(string $id)
    {
        $lead = Lead::with('faq')->findOrFail($id);
        return response()->json($lead);
    }

    /**
     * Admin: Update lead status or notes.
     */
    public function updateStatus(Request $request, string $id)
    {
        $lead = Lead::findOrFail($id);

        $validated = $request->validate([
            'status' => 'nullable|string|in:new,in_progress,contacted,closed',
            'notes'  => 'nullable|string',
        ]);

        if (isset($validated['status'])) {
            $lead->status = $validated['status'];
        }

        if (array_key_exists('notes', $validated)) {
            $lead->notes = $validated['notes'];
        }

        $lead->save();

        return response()->json($lead);
    }

    /**
     * Admin: Convert user question into an FAQ or link to existing FAQ.
     */
    public function convertFaq(Request $request, string $id)
    {
        $lead = Lead::findOrFail($id);

        $validated = $request->validate([
            'faq_id'     => 'nullable|exists:faqs,id',
            'answer'     => 'nullable|string',
            'parent_id'  => 'nullable|exists:faqs,id',
            'sort_order' => 'nullable|integer',
        ]);

        // If an existing faq_id was passed, just link it
        if (!empty($validated['faq_id'])) {
            $lead->faq_id = $validated['faq_id'];
            $lead->is_faq_added = true;
            $lead->save();
            return response()->json($lead->load('faq'));
        }

        // If answer was provided, create a new FAQ item directly
        if (!empty($validated['answer'])) {
            $faq = Faq::create([
                'question'   => $lead->question,
                'answer'     => $validated['answer'],
                'parent_id'  => $validated['parent_id'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
                'is_active'  => true,
            ]);

            $lead->faq_id = $faq->id;
            $lead->is_faq_added = true;
            $lead->save();

            return response()->json([
                'lead' => $lead->load('faq'),
                'faq'  => $faq,
            ]);
        }

        // Otherwise just toggle is_faq_added
        $lead->is_faq_added = true;
        $lead->save();

        return response()->json($lead);
    }

    /**
     * Admin: Remove the specified lead.
     */
    public function destroy(string $id)
    {
        $lead = Lead::findOrFail($id);
        $lead->delete();

        return response()->json(['message' => 'Лид успешно удален']);
    }
}
