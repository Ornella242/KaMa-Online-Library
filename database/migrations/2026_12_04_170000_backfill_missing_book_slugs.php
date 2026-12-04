<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Génère un slug pour les livres qui n'en ont pas (créés avant l'ajout
 * de la colonne slug ou insérés directement en base).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('books')
            ->where(fn ($q) => $q->whereNull('slug')->orWhere('slug', ''))
            ->orderBy('id')
            ->select(['id', 'title'])
            ->get()
            ->each(function ($book) {
                $base = Str::slug((string) $book->title) ?: 'livre';
                $slug = $base;
                $suffix = 2;

                while (DB::table('books')->where('slug', $slug)->exists()) {
                    $slug = $base.'-'.$suffix;
                    $suffix++;
                }

                DB::table('books')->where('id', $book->id)->update(['slug' => $slug]);
            });
    }

    public function down(): void
    {
        // Données uniquement : rien à annuler.
    }
};
