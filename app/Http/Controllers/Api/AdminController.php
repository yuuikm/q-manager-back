<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentSubcategory;
use App\Services\PdfParserPreviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Models\User;

class AdminController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    private const PUBLIC_DOCUMENT_COLUMNS = [
        'id', 'title', 'description', 'price', 'file_name', 'file_type', 'file_size', 'preview_file_path',
        'document_type', 'buy_number', 'category_id', 'subcategory_id', 'created_at', 'updated_at',
    ];

    private function presentPublicDocument(Document $document): Document
    {
        $document->setAttribute('has_preview', !empty($document->preview_file_path));
        return $document->makeHidden(['preview_file_path']);
    }

    private function publicDocumentsQuery(Request $request)
    {
        $query = Document::query()
            ->select(self::PUBLIC_DOCUMENT_COLUMNS)
            ->with(['category:id,name', 'subcategory:id,name,slug'])
            ->where('is_active', true)
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('category'), fn ($q, $name) => $q->whereHas('category', fn ($c) => $c->where('name', $name)))
            ->when($request->query('subcategory_id'), fn ($q, $id) => $q->where('subcategory_id', $id))
            ->when($request->query('subcategory'), fn ($q, $slug) => $q->whereHas('subcategory', fn ($c) => $c->where('slug', $slug)))
            ->when($request->query('document_type'), fn ($q, $type) => $q->where('document_type', $type))
            ->when($request->query('price') === 'free', fn ($q) => $q->where(fn ($p) => $p->whereNull('price')->orWhere('price', 0)))
            ->when($request->query('price') === 'paid', fn ($q) => $q->where('price', '>', 0));

        $this->applySearch($query, $request->query('search'), ['title', 'description', 'document_type']);

        return $this->applySort($query, $request->query('sort'), [
            'new' => ['created_at', 'desc'],
            'popular' => ['buy_number', 'desc'],
            'price_asc' => ['price', 'asc'],
            'price_desc' => ['price', 'desc'],
            'title' => ['title', 'asc'],
            'type' => ['document_type', 'asc'],
        ], 'new');
    }

    public function getPublicDocument($id)
    {
        $document = Document::select(self::PUBLIC_DOCUMENT_COLUMNS)
            ->with(['category:id,name', 'subcategory:id,name,slug'])
            ->where('is_active', true)
            ->findOrFail($id);

        return response()->json($this->presentPublicDocument($document));
    }

    public function getPublicDocuments(Request $request)
    {
        $documents = $this->publicDocumentsQuery($request)->paginate($this->perPage($request, 12, 50));
        $documents->getCollection()->each(fn ($document) => $this->presentPublicDocument($document));

        return response()->json($documents);
    }

    public function getDocumentTypes(Request $request)
    {
        $types = Document::where('is_active', true)
            ->whereNotNull('document_type')
            ->where('document_type', '!=', '')
            ->when($request->query('subcategory_id'), fn ($q, $id) => $q->where('subcategory_id', $id))
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->selectRaw('document_type, COUNT(*) as documents_count')
            ->groupBy('document_type')
            ->orderBy('document_type')
            ->get();

        return response()->json($types);
    }

    public function getDocumentsCatalog(Request $request)
    {
        $limit = max(1, min((int) $request->query('documents_limit', 4), 12));

        $categories = DocumentCategory::select('id', 'name')
            ->withCount(['documents as documents_count' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')
            ->get()
            ->filter(fn ($category) => $category->documents_count > 0)
            ->values();

        $subcategories = DocumentSubcategory::select('id', 'name', 'slug', 'description', 'category_id', 'sort_order')
            ->where('is_active', true)
            ->whereIn('category_id', $categories->pluck('id'))
            ->withCount(['documents as documents_count' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(fn ($subcategory) => $subcategory->documents_count > 0)
            ->groupBy('category_id');

        $topDocuments = function ($scope) use ($limit) {
            return Document::select('id', 'title', 'price', 'category_id', 'subcategory_id')
                ->where('is_active', true)
                ->where($scope)
                ->orderByDesc('buy_number')
                ->orderByDesc('created_at')
                ->limit($limit)
                ->get()
                ->makeHidden(['category_id', 'subcategory_id']);
        };

        $result = $categories->map(function ($category) use ($subcategories, $topDocuments) {
            $groups = ($subcategories[$category->id] ?? collect())->map(fn ($subcategory) => [
                'id' => $subcategory->id,
                'name' => $subcategory->name,
                'slug' => $subcategory->slug,
                'description' => $subcategory->description,
                'documents_count' => $subcategory->documents_count,
                'documents' => $topDocuments(fn ($q) => $q->where('subcategory_id', $subcategory->id)),
            ])->values();

            $looseCount = Document::where('is_active', true)
                ->where('category_id', $category->id)
                ->where(fn ($q) => $q->whereNull('subcategory_id')->orWhereNotIn('subcategory_id', $groups->pluck('id')))
                ->count();

            return [
                'id' => $category->id,
                'name' => $category->name,
                'documents_count' => $category->documents_count,
                'subcategories' => $groups,
                'other' => $looseCount > 0 ? [
                    'documents_count' => $looseCount,
                    'documents' => $topDocuments(fn ($q) => $q->where('category_id', $category->id)
                        ->where(fn ($s) => $s->whereNull('subcategory_id')->orWhereNotIn('subcategory_id', $groups->pluck('id')))),
                ] : null,
            ];
        });

        return response()->json([
            'documents_total' => $categories->sum('documents_count'),
            'categories' => $result,
        ]);
    }

    public function getCategories()
    {
        $categories = DocumentCategory::orderBy('name')->get();
        return response()->json($categories);
    }

    public function uploadDocument(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'category' => 'required|string|max:100',
            'subcategory' => 'nullable|string|max:100',
            'document_type' => 'nullable|string|in:' . implode(',', [
                Document::TYPE_DOCUMENTED_PROCEDURES,
                Document::TYPE_MAIN_PROCESS_MAPS,
                Document::TYPE_SUPPORTING_PROCESS_MAPS,
                Document::TYPE_MANAGEMENT_PROCESS_MAPS,
                Document::TYPE_QUALITY_MANUAL,
                Document::TYPE_PRODUCTION_INSTRUCTIONS,
                Document::TYPE_GMP_MANUAL,
            ]),
            'price' => 'required|integer|min:0',
            'preview_pages' => 'required|integer|min:1|max:10',
            'file' => 'required|file|mimes:pdf,doc,docx,txt,rtf,jpg,jpeg,png,gif|max:10240',
        ], [
            'file.required' => 'Файл обязателен для загрузки',
            'file.file' => 'Загруженный файл недействителен',
            'file.mimes' => 'Файл должен быть одного из типов: pdf, doc, docx, txt, rtf, jpg, jpeg, png, gif',
            'file.max' => 'Размер файла не должен превышать 10MB',
        ]);

        if ($validator->fails()) {
            Log::error('Document upload validation failed:', $validator->errors()->toArray());
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $file = $request->file('file');
            
            
            if (!$file || !$file->isValid()) {
                Log::error('File upload failed:', [
                    'has_file' => $request->hasFile('file'),
                    'file_valid' => $file ? $file->isValid() : false,
                    'upload_error' => $file ? $file->getError() : 'no file',
                ]);
                return response()->json(['message' => 'File upload failed'], 422);
            }
            
            $fileName = time() . '_' . $file->getClientOriginalName();
            $filePath = $file->storeAs('documents', $fileName, 'public');
            
            // Create preview file for PDFs (first 3 pages only)
            $previewFilePath = null;
            $previewFileName = null;
            $previewFileSize = null;
            
            // Note: Preview file creation will be done after document creation

            // Handle category - find existing or create new
            $categoryName = $request->category;
            $category = DocumentCategory::where('name', $categoryName)->first();
            
            if (!$category) {
                // Create new category
                $category = DocumentCategory::create([
                    'name' => $categoryName,
                    'slug' => Str::slug($categoryName),
                ]);
            }

            // Handle subcategory - find existing or create new (if provided)
            $subcategoryId = null;
            if ($request->has('subcategory') && !empty($request->subcategory)) {
                $subcategoryName = $request->subcategory;
                $subcategory = DocumentSubcategory::where('name', $subcategoryName)
                    ->where('category_id', $category->id)
                    ->first();
                
                if (!$subcategory) {
                    // Create new subcategory
                    $subcategory = DocumentSubcategory::create([
                        'name' => $subcategoryName,
                        'slug' => Str::slug($subcategoryName),
                        'category_id' => $category->id,
                    ]);
                }
                $subcategoryId = $subcategory->id;
            }

            $documentData = [
                'title' => $request->title,
                'description' => $request->description,
                'price' => $request->price,
                'file_path' => $filePath,
                'file_name' => $file->getClientOriginalName(),
                'file_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'preview_file_path' => null,
                'preview_file_name' => null,
                'preview_file_size' => null,
                'created_by' => $request->user()->id,
                'buy_number' => 0,
                'category_id' => $category->id,
                'subcategory_id' => $subcategoryId,
                'document_type' => $request->document_type,
            ];
            
            // Only add preview_pages if column exists
            if (Schema::hasColumn('documents', 'preview_pages')) {
                $documentData['preview_pages'] = $request->preview_pages ?? 3;
            }
            
            $document = Document::create($documentData);

            // Create preview file for PDFs after document creation
            if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
                // Get preview pages count
                $previewPages = 3;
                if (Schema::hasColumn('documents', 'preview_pages') && isset($document->preview_pages)) {
                    $previewPages = $document->preview_pages;
                } else {
                    $previewPages = $request->preview_pages ?? 3;
                }
                
                // Generate preview using PDF Parser + mPDF (handles compressed PDFs)
                $pdfParserService = new PdfParserPreviewService();
                
                if ($pdfParserService->isAvailable()) {
                    $success = $pdfParserService->generateDocumentPreview($document, $previewPages);
                    if ($success) {
                        Log::info('PDF preview generated successfully with PDF Parser + mPDF', [
                            'document_id' => $document->id,
                            'preview_pages' => $previewPages
                        ]);
                    } else {
                        Log::error('Failed to generate PDF preview with PDF Parser', [
                            'document_id' => $document->id,
                            'preview_pages' => $previewPages
                        ]);
                    }
                } else {
                    Log::warning('PDF Parser service not available, skipping preview generation', [
                        'document_id' => $document->id
                    ]);
                }
            }

            return response()->json([
                'message' => 'Document uploaded successfully',
                'document' => $document->load(['creator', 'category', 'subcategory']),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to upload document',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getDocuments(Request $request)
    {
        $query = Document::query()
            ->with(['creator:id,username,first_name,last_name', 'category:id,name', 'subcategory:id,name,slug'])
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('category'), fn ($q, $name) => $q->whereHas('category', fn ($c) => $c->where('name', $name)))
            ->when($request->query('subcategory_id'), fn ($q, $id) => $q->where('subcategory_id', $id))
            ->when($request->query('document_type'), fn ($q, $type) => $q->where('document_type', $type))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->query('author_id'), fn ($q, $id) => $q->where('created_by', $id))
            ->when($request->query('start_date'), fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->query('end_date'), fn ($q, $date) => $q->whereDate('created_at', '<=', $date));

        $this->applySearch($query, $request->query('search'), ['title', 'description', 'file_name']);
        $this->applySort($query, $request->query('sort'), [
            'new' => ['created_at', 'desc'],
            'old' => ['created_at', 'asc'],
            'popular' => ['buy_number', 'desc'],
            'title' => ['title', 'asc'],
        ], 'new');

        return response()->json($query->paginate($this->perPage($request, 15)));
    }

    public function updateDocument(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'category' => 'required|string|max:100',
            'subcategory' => 'nullable|string|max:100',
            'document_type' => 'nullable|string|in:' . implode(',', [
                Document::TYPE_DOCUMENTED_PROCEDURES,
                Document::TYPE_MAIN_PROCESS_MAPS,
                Document::TYPE_SUPPORTING_PROCESS_MAPS,
                Document::TYPE_MANAGEMENT_PROCESS_MAPS,
                Document::TYPE_QUALITY_MANUAL,
                Document::TYPE_PRODUCTION_INSTRUCTIONS,
                Document::TYPE_GMP_MANUAL,
            ]),
            'price' => 'required|integer|min:0',
            'preview_pages' => 'nullable|integer|min:1|max:10',
            'file' => 'nullable|file|mimes:pdf,doc,docx,txt,rtf,jpg,jpeg,png,gif|max:10240',
            'is_active' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $updateData = [
            'title' => $request->title,
            'description' => $request->description,
            'price' => $request->price,
            'is_active' => $request->is_active ?? $document->is_active,
        ];
        
        $previewPagesChanged = false;
        $oldPreviewPages = $document->preview_pages;
        
        // Only update preview_pages if provided
        if ($request->has('preview_pages')) {
            $updateData['preview_pages'] = $request->preview_pages;
            $previewPagesChanged = ($oldPreviewPages != $request->preview_pages);
        }
        
        // Handle file upload if provided
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            
            // Delete old file
            if ($document->file_path) {
                Storage::disk('public')->delete($document->file_path);
            }
            
            // Delete old preview file
            if ($document->preview_file_path) {
                Storage::disk('public')->delete($document->preview_file_path);
            }
            
            // Store new file
            $fileName = time() . '_' . $file->getClientOriginalName();
            $filePath = $file->storeAs('documents', $fileName, 'public');
            
            $updateData['file_path'] = $filePath;
            $updateData['file_name'] = $file->getClientOriginalName();
            $updateData['file_type'] = $file->getClientMimeType();
            $updateData['file_size'] = $file->getSize();
            
            // Reset preview fields (will be regenerated below)
            $updateData['preview_file_path'] = null;
            $updateData['preview_file_name'] = null;
            $updateData['preview_file_size'] = null;
        }
        
        $document->update($updateData);

        // Handle category - find existing or create new
        $categoryName = $request->category;
        $category = DocumentCategory::where('name', $categoryName)->first();
        
        if (!$category) {
            // Create new category
            $category = DocumentCategory::create([
                'name' => $categoryName,
                'slug' => Str::slug($categoryName),
            ]);
        }

        // Handle subcategory - find existing or create new (if provided)
        $subcategoryId = null;
        if ($request->has('subcategory') && !empty($request->subcategory)) {
            $subcategoryName = $request->subcategory;
            $subcategory = DocumentSubcategory::where('name', $subcategoryName)
                ->where('category_id', $category->id)
                ->first();
            
            if (!$subcategory) {
                // Create new subcategory
                $subcategory = DocumentSubcategory::create([
                    'name' => $subcategoryName,
                    'slug' => Str::slug($subcategoryName),
                    'category_id' => $category->id,
                ]);
            }
            $subcategoryId = $subcategory->id;
        }

        // Update category and subcategory relationships
        $document->update([
            'category_id' => $category->id,
            'subcategory_id' => $subcategoryId,
            'document_type' => $request->has('document_type') ? $request->document_type : $document->document_type,
        ]);
        
        // Regenerate preview if preview_pages changed or file was uploaded
        if ($previewPagesChanged || $request->hasFile('file')) {
            // Reload document to get updated values
            $document->refresh();
            
            // Only generate preview for PDFs
            $filePathForPreview = $request->hasFile('file') ? $document->file_path : $document->file_path;
            $fullOriginalPath = storage_path('app/public/' . $filePathForPreview);
            
            if (file_exists($fullOriginalPath) && strtolower(pathinfo($fullOriginalPath, PATHINFO_EXTENSION)) === 'pdf') {
                // Delete old preview file if exists
                if ($document->preview_file_path) {
                    Storage::disk('public')->delete($document->preview_file_path);
                }
                
                // Get preview pages count
                $previewPages = $document->preview_pages ?? 3;
                
                // Regenerate preview using PDF Parser + mPDF (handles compressed PDFs)
                $pdfParserService = new PdfParserPreviewService();
                
                if ($pdfParserService->isAvailable()) {
                    $success = $pdfParserService->generateDocumentPreview($document, $previewPages);
                    if ($success) {
                        Log::info('PDF preview regenerated successfully with PDF Parser + mPDF', [
                            'document_id' => $document->id,
                            'preview_pages' => $previewPages
                        ]);
                    } else {
                        Log::error('Failed to regenerate PDF preview with PDF Parser', [
                            'document_id' => $document->id,
                            'preview_pages' => $previewPages
                        ]);
                    }
                } else {
                    \Log::warning('PDF Parser service not available, skipping preview regeneration', [
                        'document_id' => $document->id
                    ]);
                }
            }
        }

        return response()->json([
            'message' => 'Document updated successfully',
            'document' => $document->load(['creator', 'category', 'subcategory']),
        ]);
    }

    public function deleteDocument($id)
    {
        $document = Document::findOrFail($id);

        // Delete the file
        if ($document->file_path) {
            Storage::disk('public')->delete($document->file_path);
        }

        // Delete the document (this will also delete pivot table entries due to cascade)
        $document->delete();

        return response()->json(['message' => 'Document deleted successfully']);
    }

    public function toggleDocumentStatus($id)
    {
        $document = Document::findOrFail($id);
        $document->update(['is_active' => !$document->is_active]);

        return response()->json([
            'message' => 'Document status updated successfully',
            'document' => $document->load(['creator', 'category', 'subcategory']),
        ]);
    }

    public function getAdmins()
    {
        $admins = User::where('role', 'admin')->orderBy('first_name')->get();
        return response()->json($admins);
    }

    public function getUsers(Request $request)
    {
        $users = User::when($request->search, function ($query, $search) {
            return $query->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%");
        })
        ->orderBy('created_at', 'desc')
        ->paginate(10);

        return response()->json($users);
    }

    public function updateUser(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $id,
            'role' => 'required|in:user,admin',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user->update([
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'role' => $request->role,
        ]);

        return response()->json([
            'message' => 'User updated successfully',
            'user' => $user,
        ]);
    }

    public function deleteUser($id)
    {
        $user = User::findOrFail($id);
        $user->delete();

        return response()->json(['message' => 'User deleted successfully']);
    }

    public function previewDocument($id)
    {
        $document = Document::findOrFail($id);

        // Use preview file if available, otherwise use main file
        $filePath = $document->preview_file_path 
            ? storage_path('app/public/' . $document->preview_file_path)
            : storage_path('app/public/' . $document->file_path);

        if (!file_exists($filePath)) {
            return response()->json(['message' => 'Preview file not found'], 404);
        }

        // Check if it's a PDF file
        $fileExtension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        
        if ($fileExtension !== 'pdf') {
            return response()->json(['message' => 'Preview is only available for PDF files'], 400);
        }

        $fileName = $document->preview_file_name ?: $document->file_name;
        
        // Log preview access
        Log::info('Document preview accessed', [
            'document_id' => $id,
            'using_preview_file' => !is_null($document->preview_file_path),
            'file_path' => $filePath,
            'file_size' => filesize($filePath)
        ]);

        // Return the PDF file for preview
        return response()->file($filePath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $fileName . '"',
        ]);
    }

    public function downloadDocument(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        if (!$document->file_path) {
            return response()->json(['message' => 'File not found'], 404);
        }

        // Check if user is authenticated
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Authentication required'], 401);
        }

        // Check if document is free or user has purchased it (and paid)
        if ($document->price > 0) {
            $purchase = \App\Models\DocumentPurchase::where('document_id', $document->id)
                ->where('user_id', $user->id)
                ->where('payment_status', 'paid')
                ->first();
            if (!$purchase) {
                return response()->json(['message' => 'Документ должен быть оплачен перед скачиванием'], 403);
            }
        }

        $filePath = storage_path('app/public/' . $document->file_path);

        if (!file_exists($filePath)) {
            return response()->json(['message' => 'File not found on disk'], 404);
        }

        // Return the file for download
        return response()->download($filePath, $document->file_name);
    }

    public function purchaseDocument(Request $request, $id)
    {
        $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'required|email|max:255',
            'company' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $document = Document::findOrFail($id);
        $user = $request->user();

        // Check if document is active
        if (!$document->is_active) {
            return response()->json(['message' => 'Document not available for purchase'], 404);
        }

        $existing = \App\Models\DocumentPurchase::where('document_id', $document->id)
            ->whereNotIn('status', ['failed', 'refunded'])
            ->where(function ($query) use ($user, $request) {
                $query->where('email', $request->email);
                if ($user) {
                    $query->orWhere('user_id', $user->id);
                }
            })
            ->latest()
            ->first();

        if ($existing) {
            return response()->json([
                'message' => $existing->payment_status === 'paid'
                    ? 'Документ уже куплен, он доступен для скачивания в личном кабинете.'
                    : 'Заказ на этот документ уже оформлен. Менеджер свяжется с вами для оплаты.',
                'payment_status' => $existing->payment_status,
            ], 409);
        }

        // Create purchase record
        $purchaseData = [
            'document_id' => $document->id,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'phone' => $request->phone,
            'email' => $request->email,
            'company' => $request->company,
            'notes' => $request->notes,
            'price_paid' => $document->price,
            'status' => 'pending',
            'payment_status' => 'created',
            'purchased_at' => now(),
        ];

        if ($user) {
            $purchaseData['user_id'] = $user->id;
            
            // Update user profile with provided data safely
            try {
                $user->update([
                    'first_name' => $request->first_name,
                    'last_name' => $request->last_name,
                    'phone' => $request->phone,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to update user profile on document purchase: ' . $e->getMessage());
            }
        }

        $purchase = \App\Models\DocumentPurchase::create($purchaseData);
        \App\Events\DocumentPurchaseSubmitted::dispatch($purchase);

        // Update buy count
        $document->increment('buy_number');

        return response()->json([
            'message' => 'Document purchased successfully',
            'purchase' => $purchase
        ]);
    }

    public function getUserPurchasedDocuments(Request $request)
    {
        $user = $request->user();
        
        if (!$user) {
            return response()->json(['message' => 'Authentication required'], 401);
        }

        $purchases = \App\Models\DocumentPurchase::with([
                'document:id,title,price,file_name,file_type,file_size,category_id,subcategory_id',
                'document.category:id,name',
            ])
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['failed', 'refunded'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'purchases' => $purchases,
        ]);
    }
}
