<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Potensi;
use Illuminate\Http\Request;

class ExportController extends Controller
{
    /**
     * GET /api/admin/export/potensi
     * Unduh semua data Potensi sebagai file CSV (UTF-8 BOM, pemisah titik koma).
     */
    public function potensi(Request $request)
    {
        $filename = 'potensi-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'w');

            // BOM UTF-8 agar Excel terbuka dengan encoding yang benar
            fwrite($handle, "\xEF\xBB\xBF");

            // Baris header
            fputcsv($handle, [
                'ID', 'Nama', 'Kategori', 'Pemilik', 'WhatsApp',
                'Alamat', 'Lokasi', 'Deskripsi', 'Status',
                'Dibuat', 'Ditinjau', 'Alasan Penolakan', 'Jumlah Foto',
            ], ';');

            // Ambil semua data dengan chunk agar hemat memori
            Potensi::with('category')
                ->withCount('images')
                ->latest()
                ->chunk(200, function ($rows) use ($handle) {
                    foreach ($rows as $p) {
                        fputcsv($handle, [
                            $p->id,
                            $this->sanitize($p->name),
                            $this->sanitize($p->category?->name ?? ''),
                            $this->sanitize($p->owner_name),
                            $this->sanitize($p->whatsapp),
                            $this->sanitize($p->address),
                            $this->sanitize($p->location ?? ''),
                            $this->sanitize($p->description),
                            $this->sanitize($p->status),
                            $p->created_at?->format('Y-m-d H:i:s') ?? '',
                            $p->reviewed_at?->format('Y-m-d H:i:s') ?? '',
                            $this->sanitize($p->rejection_reason ?? ''),
                            $p->images_count,
                        ], ';');
                    }
                });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Cegah CSV/formula injection: awalan karakter berbahaya diberi tanda petik tunggal.
     */
    private function sanitize(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $first = $value[0];

        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
