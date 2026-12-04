<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Spatie\PdfToImage\Pdf;
use App\Models\Book;
use Illuminate\Support\Facades\Auth;
use App\Models\Category;
use Illuminate\Support\Str;
use App\Models\Subcategory;
use App\Models\PublicationFee;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;
use Imagick;
use ImagickException;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Services\PublicationService;
use App\Notifications\BookResubmittedNotification;
use Illuminate\Support\Facades\DB;



class BooksController extends Controller
{

    /**
     * Liste des livres de l'auteur connecté
     */
   
    public function listBooks(Request $request, PublicationService $publicationService)
    {
        $userId = Auth::id();

        $query = Book::query()
            ->where('user_id', $userId)
            ->where('status', '!=', Book::STATUS_WITHDRAWAL_REQUESTED)
            ->with([
                'category',
                'subcategory',
                'publicationPayment',
            ]);

        if ($request->filled('search')) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }

        if (
            $request->filled('status') &&
            in_array($request->string('status')->toString(), Book::STATUSES, true)
        ) {
            $query->where('status', $request->string('status')->toString());
        }

        if (
            $request->filled('type') &&
            in_array($request->string('type')->toString(), ['ebook', 'audio'], true)
        ) {
            $query->where('type', $request->string('type')->toString());
        }

        switch ($request->sort) {
            case 'oldest':
                $query->oldest();
                break;

            case 'price_high':
                $query->orderBy('price', 'desc');
                break;

            case 'price_low':
                $query->orderBy('price', 'asc');
                break;

            default:
                $query->latest();
                break;
        }

        $books = $query
            ->paginate(9)
            ->withQueryString();

        $authorBooks = Book::query()
            ->where('user_id', $userId)
            ->where('status', '!=', Book::STATUS_WITHDRAWAL_REQUESTED);

        $stats = [
            'total' => (clone $authorBooks)->count(),
            'published' => (clone $authorBooks)->where('status', Book::STATUS_PUBLISHED)->count(),
            'validation' => (clone $authorBooks)->whereIn('status', [
                Book::STATUS_WAITING_REVIEW,
                Book::STATUS_UNDER_REVIEW,
            ])->count(),
            'drafts' => (clone $authorBooks)->where('status', Book::STATUS_DRAFT)->count(),
            'revisions' => (clone $authorBooks)->where('status', Book::STATUS_REVISION_REQUIRED)->count(),
        ];

        $publicationFees = PublicationFee::query()
            ->get()
            ->keyBy('book_type');

        return view('writer.books.index', [
            'books' => $books,
            'stats' => $stats,
            'publicationFees' => $publicationFees,
            'paymentRequired' => $publicationService->shouldRequirePayment(),
        ]);
    }


    /**
     * Afficher le formulaire d'ajout
     */
    public function create()
    {
        $categories = Category::with('subcategories')->get();

        return view('writer.books.create', compact('categories'));
    }

    public function getSubcategories(int $category)
    {
        $subcategories = \App\Models\Subcategory::query()
                    ->where('category_id', $category)
                    ->get();
        return response()->json($subcategories);
    }

    /**
     * Enregistrer un nouveau livre
     */
    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category_id' => [
                'required',
                'exists:categories,id'
            ],
            'subcategory_id' => [
                'required',
                'exists:subcategories,id'
            ],
            'short_description' => 'required|string',
            'type' => [
                'required',
                'in:ebook,audio'
            ],
            'price' => 'required|numeric|min:0',
            'pages' => [
                'required_if:type,ebook',
                'nullable',
                'integer',
                'min:1'
            ],
            'duration' => [
                'required_if:type,audio',
                'nullable',
                'string',
                'regex:/^\d{1,3}:[0-5]\d:[0-5]\d$/'
            ],
            'language' => 'required|string|max:50',
            'publication_year' => 'required|digits:4',
            'cover_image' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:1024'
            ],
            'ebook_file' => [
                'required_if:type,ebook',
                'file',
                'mimes:pdf',
                'max:102400'
            ],
            'audio_file' => [
                'required_if:type,audio',
                'file',
                'mimes:mp3',
                'max:102400'
            ],
            'preview_type' => 'required|in:text,pages',
            'long_description' => 'required_if:preview_type,text|nullable|string',
            'preview_start_page' => 'required_if:preview_type,pages|nullable|integer|min:1',
            'preview_end_page' => 'required_if:preview_type,pages|nullable|integer|gte:preview_start_page',
            'copyright_accepted' => [
                'required',
                'accepted'
            ],
        ]);

        if ($request->preview_type === 'pages') {
            $totalPreviewPages = $request->preview_end_page - $request->preview_start_page + 1;
            if ($totalPreviewPages > 5) {
                return back()
                    ->withErrors([
                        'preview_end_page' => 'Vous pouvez sélectionner au maximum 5 pages.'
                    ])
                    ->withInput();
            }
        }


        // Upload et optimisation de la couverture en WebP
        $cover = $request->file('cover_image');

        $imagick = new Imagick();

        try {
            $imagick->readImage($cover->getRealPath());

            // Redimensionner sans déformer l'image
            $imagick->thumbnailImage(600, 900, true, true);

            // Conversion WebP
            $imagick->setImageFormat('webp');
            $imagick->setImageCompressionQuality(85);

            // Générer un nom unique
            $coverName = Str::uuid() . '.webp';

            $coverPath = 'books/covers/' . $coverName;

            // Enregistrer sur le disque public
            Storage::disk('public')->put(
                $coverPath,
                $imagick->getImagesBlob()
            );

        } catch (\ImagickException $e) {
            \Illuminate\Support\Facades\Log::error(
                'Erreur lors de l’optimisation de la couverture.',
                [
                    'error' => $e->getMessage(),
                ]
            );

            throw new \RuntimeException(
                'Impossible de traiter la couverture du livre.',
                0,
                $e
            );

        } finally {
            $imagick->clear();
            $imagick->destroy();
        }

        // Upload ebook/audio
        if ($request->type === 'ebook') {
            $file = $request->file('ebook_file');
            $fileType = 'pdf';
        } else {
            $file = $request->file('audio_file');
            $fileType = 'mp3';
        }

        $fileName = Str::uuid().'-'.Str::slug(
            pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)
        )
        .'.'.$file->getClientOriginalExtension();

        if($request->type === 'ebook'){
            $filePath = $file->storeAs(
            'ebooks',
            $fileName,
            'local'
        );
        } else {
               $filePath = $file->storeAs(
            'audios',
            $fileName,
            'local'
        );
        }

       $fileSize = $file->getSize();
       $book = Book::create([
            // auteur connecté
            'user_id' => Auth::id(),
            'category_id' => $request->category_id,
            'subcategory_id' => $request->subcategory_id,
            'title' => $request->title,
            'short_description' => $request->short_description,
            'long_description' => $request->preview_type == 'text'
                                ? $request->long_description
                                : null,
            'preview_type' => $request->preview_type,
            'preview_start_page' => $request->preview_type == 'pages'
                ? $request->preview_start_page
                : null,
            'preview_end_page' => $request->preview_type == 'pages'
                ? $request->preview_end_page
                : null,
            'duration' => $request->duration,
            'type' => $request->type,
            'price' => $request->price,
            'pages' => $request->pages,
            'language' => $request->language,
            'publication_year' => $request->publication_year,
            // fichiers
            'cover_image' => $coverPath,
            'file_path' => $filePath,
            'original_file_name' => $file->getClientOriginalName(),
            'file_type' => $file->getClientOriginalExtension(),
            'file_size' => $file->getSize(),
            'status' => 'draft',
            'copyright_accepted' => true,
            'copyright_accepted_at' => now(),
        ]);

        if (
            $book->type === 'ebook' &&
            $book->preview_type === 'pages'
        ) {
            $this->generatePreviewPages($book);
        }

        return redirect()
            ->route('writer.books')
            ->with(
                'book_created',
                [
                    'book_id' => $book->id,
                    'message' => 'Votre livre a été ajouté avec succès. Veuillez régler les frais de publication afin de poursuivre sa mise en ligne.'
                ]
            );
    }

    public function show(Book $book)
    {
        $this->authorize('view', $book);

        $book->load(['author', 'category', 'subcategory']);

        $previewStart = $book->preview_start_page;
        $previewEnd = $book->preview_end_page;
        $activeSponsorship = $book->activeSponsorship()->with('plan')->first();

        return view('writer.books.show', compact(
            'book',
            'previewStart',
            'previewEnd',
            'activeSponsorship'
        ));
    }

    public function edit(Book $book)
    {
        $this->authorize('update', $book);
        abort_unless(
            in_array($book->status, ['draft', 'revision_required', 'waiting_review', 'under_review','published'], true),
            409,
            'Ce livre ne peut plus être modifié dans son état actuel.'
        );

        $categories = Category::all();

        $subcategories = $book->category->subcategories;

        return view('writer.books.edit', compact(
            'book',
            'categories',
            'subcategories'
        ));
    }

    public function update(Request $request, Book $book)
    {
        $this->authorize('update', $book);
        abort_unless(
            in_array($book->status, ['draft', 'revision_required', 'waiting_review', 'under_review', 'published'], true),
            409,
            'Ce livre ne peut plus être modifié dans son état actuel.'
        );

        if ($book->status === 'waiting_review' || $book->status === 'under_review' || $book->status === 'published' )
        {

            if (
                $request->hasFile('cover_image')
                || $request->hasFile('ebook_file')
                || $request->hasFile('audio_file')
            ) {
                return back()
                    ->withErrors([
                        'file' => 'La couverture et le fichier du livre ne peuvent plus être modifiés.',
                    ])
                    ->withInput();
            }

            $request->validate([

                'category_id' => [
                    'required',
                    'exists:categories,id'
                ],

                'subcategory_id' => [
                    'required',
                    'exists:subcategories,id'
                ],

                'language' => [
                    'required',
                    'string',
                    'max:50'
                ],

                'publication_year' => [
                    'required',
                    'digits:4'
                ],

                'price' => [
                    'required',
                    'numeric',
                    'min:0'
                ],

                'short_description' => [
                    'required',
                    'string'
                ],

               'preview_type' => [
                    'required_if:type,ebook',
                    'nullable',
                    'in:text,pages'
                ],

                'long_description' => [
                    'required_if:preview_type,text',
                    'nullable',
                    'string'
                ],

               'preview_start_page' => [
                    'required_if:preview_type,pages',
                    'nullable',
                    'integer',
                    'min:1'
                ],

                'preview_end_page' => [
                    'required_if:preview_type,pages',
                    'nullable',
                    'integer',
                    'gte:preview_start_page'
                ],

            ]);

            if (
                $book->type === 'ebook'
                && $request->preview_type === 'pages'
                && ((int) $request->preview_end_page - (int) $request->preview_start_page + 1) > 5
            ) {
                return back()
                    ->withErrors([
                        'preview_end_page' => 'Vous pouvez sélectionner au maximum 5 pages consécutives.',
                    ])
                    ->withInput();
            }


            /*
            |--------------------------------------------------------------------------
            | Sauvegarde ancien aperçu
            |--------------------------------------------------------------------------
            */

            $oldPreviewType = $book->preview_type;

            $oldStartPage = $book->preview_start_page;

            $oldEndPage = $book->preview_end_page;



            /*
            |--------------------------------------------------------------------------
            | Vérification changement aperçu
            |--------------------------------------------------------------------------
            */

            $previewChanged =
                $oldPreviewType !== $request->preview_type ||
                (int) $oldStartPage !== (int) $request->preview_start_page ||
                (int) $oldEndPage !== (int) $request->preview_end_page;



            /*
            |--------------------------------------------------------------------------
            | Mise à jour informations autorisées
            |--------------------------------------------------------------------------
            */

            $book->update([

                'category_id' => $request->category_id,

                'subcategory_id' => $request->subcategory_id,

                'language' => $request->language,

                'publication_year' => $request->publication_year,

                'price' => $request->price,

                'short_description' => $request->short_description,

                'preview_type' => $book->type === 'audio'
                                ? 'text'
                                : $request->preview_type,

                'long_description' => $book->type === 'audio'
                ? $request->long_description
                : (
                    $request->preview_type === 'text'
                        ? $request->long_description
                        : null
                ),

                'preview_start_page' => $book->type === 'ebook' && $request->preview_type === 'pages'
                    ? $request->preview_start_page
                    : null,

                'preview_end_page' => $book->type === 'ebook' && $request->preview_type === 'pages'
                    ? $request->preview_end_page
                    : null,

            ]);



            /*
            |--------------------------------------------------------------------------
            | Suppression anciennes pages preview
            |--------------------------------------------------------------------------
            */

           if (
                $previewChanged &&
                $oldPreviewType === 'pages'
            ) {

                Storage::disk('local')
                    ->deleteDirectory(
                        'books/previews/'.$book->id
                    );

            }

            /*
            |--------------------------------------------------------------------------
            | Génération nouvelles pages preview
            |--------------------------------------------------------------------------
            */

            if (
                $previewChanged &&
                $book->fresh()->preview_type === 'pages'
            ) {
                try {
                    $this->generatePreviewPages($book->fresh());
                } catch (\Throwable $exception) {
                    report($exception);

                    return redirect()
                        ->route('writer.books.edit', $book)
                        ->with(
                            'error',
                            'Les informations ont été enregistrées, mais l’extrait PDF n’a pas pu être régénéré : '.$exception->getMessage()
                        );
                }
            }



            return redirect()
                ->route('writer.books')
                ->with(
                    'success',
                    'Les informations du livre ont été mises à jour.'
                );
        }


        // Code book status draft / revision_required
        $request->validate([

            'title' => [
                'required',
                'string',
                'max:255'
            ],

            'category_id' => [
                'required'
            ],

            'subcategory_id' => [
                'required'
            ],

            'type' => [
                'required',
                'in:ebook,audio'
            ],

            'language' => [
                'required'
            ],

            'publication_year' => [
                'required'
            ],

            'price' => [
                'required',
                'numeric'
            ],

            'pages' => [
                'required_if:type,ebook',
                'nullable',
                'integer',
                'min:1'
            ],

            'duration' => [
                'required_if:type,audio',
                'nullable',
                'string',
                'regex:/^\d{1,3}:[0-5]\d:[0-5]\d$/'
            ],

            'short_description' => [
                'required'
            ],

            'preview_type' => [
                'required_if:type,ebook',
                'nullable',
                'in:text,pages'
            ],

            'long_description' => [
                'required_if:preview_type,text',
                'nullable',
                'string'
            ],

            'preview_start_page' => [
                'required_if:preview_type,pages',
                'nullable',
                'integer',
                'min:1'
            ],

            'preview_end_page' => [
                'required_if:preview_type,pages',
                'nullable',
                'integer',
                'gte:preview_start_page'
            ],

            // Couverture
            'cover_image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png',
                'max:2048'
            ],


            // Fichiers livre
            'ebook_file' => [
                'nullable',
                'file',
                'mimes:pdf',
                'max:102400'
            ],

            'audio_file' => [
                'nullable',
                'file',
                'mimes:mp3',
                'max:102400'
            ],

        ]);

        if (
            $request->type === 'ebook'
            && $request->preview_type === 'pages'
            && ((int) $request->preview_end_page - (int) $request->preview_start_page + 1) > 5
        ) {
            return back()
                ->withErrors([
                    'preview_end_page' => 'Vous pouvez sélectionner au maximum 5 pages consécutives.',
                ])
                ->withInput();
        }

        /*Vérification changement de type*/

        if(
            $book->type !== $request->type &&
            !$request->hasFile('ebook_file') &&
            !$request->hasFile('audio_file')
        ){

            return back()
                ->withErrors([
                    'file' => 'Veuillez télécharger le fichier correspondant au nouveau type.'
                ])
                ->withInput();

        }

        $oldPreviewType = $book->preview_type;
        $oldStartPage = $book->preview_start_page;
        $oldEndPage = $book->preview_end_page;

        $previewType = $request->type === 'audio'
            ? 'text'
            : ($request->preview_type ?: 'text');

        /* Données du livre*/

        $data = [

            'title' => $request->title,

            'category_id' => $request->category_id,

            'subcategory_id' => $request->subcategory_id,

            'type' => $request->type,

            'language' => $request->language,

            'publication_year' => $request->publication_year,

            'price' => $request->price,

            'pages' => $request->type === 'ebook' ? $request->pages : null,

            'duration' => $request->type === 'audio' ? $request->duration : null,

            'short_description' => $request->short_description,

            'preview_type' => $previewType,

            'long_description' => $previewType === 'text'
                ? $request->long_description
                : null,

            'preview_start_page' => $request->type === 'ebook' && $previewType === 'pages'
                ? $request->preview_start_page
                : null,

            'preview_end_page' => $request->type === 'ebook' && $previewType === 'pages'
                ? $request->preview_end_page
                : null,

        ];

        $previewChanged =
            $oldPreviewType !== $data['preview_type']
            || (int) $oldStartPage !== (int) ($data['preview_start_page'] ?? 0)
            || (int) $oldEndPage !== (int) ($data['preview_end_page'] ?? 0);

        /* Mise à jour couverture */

        if($request->hasFile('cover_image')){
            if(
                $book->cover_image &&
                Storage::disk('public')->exists($book->cover_image)
            ){

                Storage::disk('public')
                    ->delete($book->cover_image);

            }

            $data['cover_image'] = $request
                ->file('cover_image')
                ->store(
                    'books/covers',
                    'public'
                );

        }

        /* Mise à jour fichier ebook/audio*/

        $file = null;
        if(
            $request->type === 'ebook' &&
            $request->hasFile('ebook_file')
        ){
            $file = $request->file('ebook_file');
            $fileType = 'pdf';
        }

        elseif(
            $request->type === 'audio' &&
            $request->hasFile('audio_file')
        ){
            $file = $request->file('audio_file');
            $fileType = 'mp3';
        }

        if($file){
            // Suppression ancien fichier
            if(
                $book->file_path &&
                Storage::disk('local')->exists($book->file_path)
            ){

                Storage::disk('local')
                    ->delete($book->file_path);

            }



            // Nouveau nom propre

            $fileName = time().'_'.
                Str::slug(
                    pathinfo(
                        $file->getClientOriginalName(),
                        PATHINFO_FILENAME
                    )
                )
                .'.'.$file->getClientOriginalExtension();



            // Stockage selon le type

            if($request->type === 'ebook'){


                $filePath = $file->storeAs(
                    'ebooks',
                    $fileName,
                    'local'
                );


            }else{


                $filePath = $file->storeAs(
                    'audios',
                    $fileName,
                    'local'
                );


            }



            $data['file_path'] = $filePath;

            $data['original_file_name'] = $file->getClientOriginalName();

            $data['file_type'] = $file->getClientOriginalExtension();

            $data['file_size'] = $file->getSize();

            $previewChanged = $previewChanged || ($previewType === 'pages');


        }

        /* Enregistrement */
        $wasRevisionRequired = $book->status === 'revision_required';

        $book->update($data);

        if ($previewChanged && $oldPreviewType === 'pages') {
            Storage::disk('local')->deleteDirectory('books/previews/'.$book->id);
        }

        if ($previewChanged && $book->fresh()->preview_type === 'pages') {
            try {
                $this->generatePreviewPages($book->fresh());
            } catch (\Throwable $exception) {
                report($exception);

                return redirect()
                    ->route('writer.books.edit', $book)
                    ->with(
                        'error',
                        'Les informations ont été enregistrées, mais l’extrait PDF n’a pas pu être régénéré : '.$exception->getMessage()
                    );
            }
        }

        if ($wasRevisionRequired) {
            return $this->sendBackForReview($book);
        }

        return redirect()
            ->route('writer.books')
            ->with(
                'success',
                'Livre modifié avec succès.'
            );
    }

    public function resubmit(Book $book)
    {
        $this->authorize('update', $book);

        if ($book->status !== 'revision_required') {
            abort(403);
        }

        return $this->sendBackForReview($book);
    }

    /**
     * Renvoie un livre corrigé vers la validation éditoriale.
     */
    private function sendBackForReview(Book $book)
    {
        $book->update([
            'status' => 'waiting_review',
            'rejection_reason' => null,
        ]);

        $admins = User::whereHas('role', function ($query) {
            $query->where('name', 'admin');
        })->get();

        foreach ($admins as $admin) {
            $admin->notify(new BookResubmittedNotification($book));
        }

        return redirect()
            ->route('writer.books')
            ->with(
                'success',
                'Vos corrections ont été enregistrées et le livre a été renvoyé pour validation éditoriale.'
            );
    }

    public function withdraw(Book $book)
    {
        DB::transaction(function () use ($book) {

            $lockedBook = Book::query()
                ->lockForUpdate()
                ->findOrFail($book->id);

            $this->authorize('withdraw', $lockedBook);

            abort_unless(
                $lockedBook->status === Book::STATUS_PUBLISHED,
                409,
                'Seul un livre publié peut être retiré du catalogue.'
            );

            $lockedBook->update([
                'status' => Book::STATUS_WITHDRAWAL_REQUESTED,
                'withdrawal_requested_at' => now(),
            ]);
        });

        return redirect()
            ->route('writer.books')
            ->with(
                'success',
                'Votre livre a été retiré du catalogue. Les lecteurs qui l’ont déjà acheté conservent leur accès.'
            );
    }

    public function destroy(Book $book)
    {
        $this->authorize('delete', $book);
        abort_unless(
            in_array($book->status, ['draft', 'revision_required'], true),
            409,
            'Seul un brouillon ou un livre à corriger peut être supprimé.'
        );

        /* Supprimer la couverture */

        if(
            $book->cover_image &&
            Storage::disk('public')->exists($book->cover_image)
        ){

            Storage::disk('public')
                ->delete($book->cover_image);

        }

        /* Supprimer le fichier PDF / MP3 */

        if(
            $book->file_path &&
            Storage::disk('local')->exists($book->file_path)
        ){

            Storage::disk('local')
                ->delete($book->file_path);

        }

        /* Supprimer le livre */
        // $book->delete();
        \App\Models\Book::destroy($book->id);
        return redirect()
            ->route('writer.books')
            ->with(
                'success',
                'Livre supprimé avec succès.'
            );

    }



    public function deposit(Book $book)
    {
        $this->authorize('view', $book);

        abort_unless($book->status === 'draft', 409, 'Ce livre ne peut pas être payé dans son état actuel.');

        $fee = PublicationFee::forType($book->type);
        abort_unless(
            $fee && (float) $fee->amount > 0,
            503,
            'Les frais de publication ne sont pas encore configurés pour ce format.'
        );

        $stripe = app(\App\Services\StripeService::class);
        $lomi = app(\App\Services\LomiService::class);

        return view(
            'writer.books.deposit',
            [
                'book' => $book,
                'fee' => $fee,
                'stripeConfigured' => $stripe->isConfigured(),
                'stripeTestMode' => $stripe->isTestMode(),
                'lomiConfigured' => $lomi->isConfigured(),
                'lomiSandbox' => $lomi->isSandbox(),
                'lomiQuote' => $lomi->quoteForDisplay((float) $fee->amount),
            ]
        );
    }

    public function boost(Book $book)
    {
        $this->authorize('update', $book);
        abort_unless($book->status === 'published', 409, 'Seul un livre publié peut être sponsorisé.');

        $social = Auth::user()->socialProfile;

        return view('writer.books.boost', compact('book', 'social'));
    }

    public function dashboard()
    {
        $books = Auth::user()
            ->books()
            ->latest()
            ->take(5)
            ->get();
        return view('writer.dashboard', compact('books'));
    }


    /**
     * Demande de publication après paiement
     */
    public function publish(Book $book)
    {
        $this->authorize('update', $book);

        abort_unless($book->status === 'draft', 409, 'Ce livre ne peut pas être soumis dans son état actuel.');

        return redirect()
            ->route('writer.books.deposit', $book);
    }




    private function generatePreviewPages(Book $book): string
    {
        if ($book->type !== 'ebook' || $book->preview_type !== 'pages') {
            return 'Preview non requis';
        }

        if (! $book->file_path || ! Storage::disk('local')->exists($book->file_path)) {
            throw new \RuntimeException('Le fichier PDF du livre est introuvable.');
        }

        if (! extension_loaded('imagick')) {
            throw new \RuntimeException('Imagick n’est pas disponible pour PHP.');
        }

        $pdfPath = Storage::disk('local')->path($book->file_path);
        $folder = storage_path('app/private/books/previews/'.$book->id);

        if (! is_dir($folder) && ! mkdir($folder, 0755, true) && ! is_dir($folder)) {
            throw new \RuntimeException('Impossible de créer le dossier des aperçus.');
        }

        $start = (int) $book->preview_start_page;
        $end = (int) $book->preview_end_page;

        if ($start < 1 || $end < $start || ($end - $start + 1) > 5) {
            throw new \RuntimeException('La plage de pages d’aperçu est invalide (1 à 5 pages consécutives).');
        }

        $pageCount = $this->getPdfPageCount($pdfPath);

        if ($pageCount !== null && $end > $pageCount) {
            throw new \RuntimeException(
                "Ce PDF ne contient que {$pageCount} page(s). Choisissez une plage entre 1 et {$pageCount}."
            );
        }

        try {
        for ($pageNumber = $start; $pageNumber <= $end; $pageNumber++) {
            $imagick = new Imagick();

            try {
                $imagick->setResolution(150, 150);
                $imagick->readImage($pdfPath.'['.($pageNumber - 1).']');
                $imagick->setImageFormat('webp');
                $imagick->setImageCompressionQuality(85);

                $destination = $folder.'/page-'.$pageNumber.'.webp';

                if (! $imagick->writeImage($destination)) {
                    throw new \RuntimeException(
                        "Impossible d'enregistrer l'aperçu de la page {$pageNumber}."
                    );
                }
            } finally {
                $imagick->clear();
                $imagick->destroy();
            }
        }
        } catch (ImagickException $e) {
        Log::error('Erreur de génération des aperçus PDF avec Imagick.', [
                'book_id' => $book->id,
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException(
                'Impossible de générer les aperçus PDF avec Imagick.',
                0,
                $e
            );
        }
            return 'Preview généré';
    }


    private function resolvePdftoppmBinary(): string
    {
        foreach (['/usr/local/bin/pdftoppm', '/opt/homebrew/bin/pdftoppm'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        $output = [];
        $exitCode = 0;
        exec('command -v pdftoppm 2>/dev/null', $output, $exitCode);
        if ($exitCode === 0 && ! empty($output[0]) && is_executable($output[0])) {
            return $output[0];
        }

        throw new \RuntimeException(
            'L’outil pdftoppm (Poppler) n’est pas installé ou inaccessible pour PHP.'
        );
    }

    private function getPdfPageCount(string $pdfPath): ?int
    {
        if (!extension_loaded('imagick') || !is_file($pdfPath)) {
            return null;
        }

        $imagick = null;

        try {
            $imagick = new Imagick();
            $imagick->pingImage($pdfPath);

            $pageCount = $imagick->getNumberImages();

            return $pageCount > 0 ? $pageCount : null;

        } catch (\ImagickException $e) {
            \Log::warning('Impossible de compter les pages du PDF avec Imagick.', [
                'file' => basename($pdfPath),
                'error' => $e->getMessage(),
            ]);

            return null;

        } finally {
            if ($imagick instanceof Imagick) {
                $imagick->clear();
                $imagick->destroy();
            }
        }
    }

    public function previewPage(Book $book, $page)
    {

        // Vérifier que la page demandée est autorisée

        if(
            $page < $book->preview_start_page ||
            $page > $book->preview_end_page
        ){

            abort(403);

        }



        $path = storage_path(
            'app/private/books/previews/'
            .$book->id.
            '/page-'.$page.'.webp'
        );



        if(!file_exists($path)){

            abort(404);

        }



        return response()->file($path,[

            'Content-Type'=>'image/webp',

            'Cache-Control'=>'private, max-age=3600',

            'X-Robots-Tag'=>'noindex'

        ]);

    }

    public function previewPdf(Book $book)
    {

        abort_unless(
            $book->preview_type === 'pages',
            403
        );

        $path = storage_path(
            'app/public/' . $book->file_path
        );

        if(!file_exists($path)){
            abort(404);
        }

        return response()->file($path, [
            'Content-Type'=>'application/pdf',
            'Content-Disposition'=>'inline',
            'X-Robots-Tag'=>'noindex'
        ]);

    }

    public function previewFile(Book $book)
    {
        $this->authorize('viewFile', $book);


        if ($book->type !== 'ebook') {
            abort(404);
        }


        if (!Storage::disk('local')->exists($book->file_path)) {
            abort(404);
        }


        return response()->file(
            Storage::disk('local')->path($book->file_path),
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.basename($book->original_file_name ?: $book->file_path).'"',
                'X-Frame-Options' => 'SAMEORIGIN',
            ]
        );
    }

    public function streamAudio(Book $book)
    {
        // Vérifie que l'auteur est bien propriétaire
        $this->authorize('viewFile', $book);


        if ($book->type !== 'audio') {
            abort(404);
        }


        if (!Storage::disk('local')->exists($book->file_path)) {
            abort(404);
        }


        return response()->file(
            Storage::disk('local')->path($book->file_path),
            [
                'Content-Type' => 'audio/mpeg',
                'Content-Disposition' => 'inline; filename="'.basename($book->original_file_name ?: $book->file_path).'"',
            ]
        );
    }

}
