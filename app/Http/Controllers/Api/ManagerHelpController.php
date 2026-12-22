<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ManagerHelp;
use App\Models\ManagerHelpCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ManagerHelpController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    public function index(Request $request)
    {
        $admin = $this->isAdminRequest($request);

        $query = ManagerHelp::query()
            ->with('category:id,name,slug')
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('category'), fn ($q, $slug) => $q->whereHas('category', fn ($c) => $c->where('slug', $slug)->orWhere('name', $slug)))
            ->when($request->query('kind') === 'file', fn ($q) => $q->whereNotNull('file_path'))
            ->when($request->query('kind') === 'video', fn ($q) => $q->whereNull('file_path')->whereNotNull('youtube_url'))
            ->when($request->query('kind') === 'article', fn ($q) => $q->whereNull('file_path')->whereNull('youtube_url'))
            ->when($request->query('start_date'), fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->query('end_date'), fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
            ->when($request->query('exclude'), fn ($q, $id) => $q->where('id', '!=', $id));

        if (!$admin) {
            $query->where('is_active', true);
        } elseif ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $this->applySearch($query, $request->query('search'), ['title', 'description']);
        $this->applySort($query, $request->query('sort'), [
            'new' => ['created_at', 'desc'],
            'old' => ['created_at', 'asc'],
            'title' => ['title', 'asc'],
        ], 'new');

        $helps = $query->paginate($this->perPage($request, 15, 50));
        $helps->getCollection()->transform(function (ManagerHelp $help) {
            $text = trim(strip_tags((string) $help->description));
            $help->setAttribute('excerpt', $this->excerpt($help->description));
            $help->setAttribute('reading_minutes', max(1, (int) round(count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY)) / 180)));
            return $help->makeHidden('description');
        });

        return response()->json($helps);
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'nullable|string|max:255',
            'category_id' => 'nullable|exists:manager_help_categories,id',
            'description' => 'nullable|string',
            'document' => 'nullable|file|mimes:pdf,doc,docx|max:10240', // 10MB
            'youtube_url' => 'nullable|url|max:255',
            'is_active' => 'boolean',
        ]);

        $data = $request->only(['title', 'description', 'youtube_url', 'is_active']);
        
        // Handle category
        if ($request->has('category') && $request->category) {
            $categoryName = $request->category;
            $category = ManagerHelpCategory::where('name', $categoryName)->first();
            
            if (!$category) {
                // Create new category
                $category = ManagerHelpCategory::create([
                    'name' => $categoryName,
                    'slug' => Str::slug($categoryName),
                ]);
            }
            $data['category_id'] = $category->id;
        } elseif ($request->has('category_id')) {
            $data['category_id'] = $request->category_id;
        }

        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;
        $data['slug'] = Str::slug($request->title);

        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $data['file_path'] = $file->store('manager_help/documents', 'public');
            $data['file_name'] = $file->getClientOriginalName();
        }

        $help = ManagerHelp::create($data);
        return response()->json($help->load('category'), 201);
    }

    public function show(Request $request, $id)
    {
        $help = ManagerHelp::with('category:id,name,slug')
            ->when(!$this->isAdminRequest($request), fn ($q) => $q->where('is_active', true))
            ->findOrFail($id);

        return response()->json($help);
    }

    public function update(Request $request, $id)
    {
        $help = ManagerHelp::findOrFail($id);

        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'nullable|string|max:255',
            'category_id' => 'nullable|exists:manager_help_categories,id',
            'description' => 'nullable|string',
            'document' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
            'youtube_url' => 'nullable|url|max:255',
            'is_active' => 'boolean',
        ]);

        $data = $request->only(['title', 'description', 'youtube_url', 'is_active']);

        // Handle category
        if ($request->has('category') && $request->category) {
            $categoryName = $request->category;
            $category = ManagerHelpCategory::where('name', $categoryName)->first();
            
            if (!$category) {
                $category = ManagerHelpCategory::create([
                    'name' => $categoryName,
                    'slug' => Str::slug($categoryName),
                ]);
            }
            $data['category_id'] = $category->id;
        } elseif ($request->has('category_id')) {
            $data['category_id'] = $request->category_id;
        }
        $data['slug'] = Str::slug($request->title);

        if ($request->hasFile('document')) {
            // Delete old file
            if ($help->file_path) {
                Storage::disk('public')->delete($help->file_path);
            }
            $file = $request->file('document');
            $data['file_path'] = $file->store('manager_help/documents', 'public');
            $data['file_name'] = $file->getClientOriginalName();
        }

        $help->update($data);
        return response()->json($help->load('category'));
    }

    public function destroy($id)
    {
        $help = ManagerHelp::findOrFail($id);
        
        if ($help->file_path) {
            Storage::disk('public')->delete($help->file_path);
        }

        $help->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }

    public function toggleStatus($id)
    {
        $help = ManagerHelp::findOrFail($id);
        $help->update(['is_active' => !$help->is_active]);

        return response()->json([
            'message' => 'Status updated successfully',
            'help' => $help->load('category'),
        ]);
    }
}
