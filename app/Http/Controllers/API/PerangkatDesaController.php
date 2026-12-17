<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\PerangkatDesa;
use App\Services\ImageOptimizer;
use App\Services\MediaStorage;
use Illuminate\Http\Request;

class PerangkatDesaController extends Controller
{
    /**
     * GET /api/perangkat-desa (publik)
     * Mengembalikan daftar perangkat desa terurut.
     */
    public function index()
    {
        $data = PerangkatDesa::orderBy('sort_order', 'asc')
            ->orderBy('id', 'asc')
            ->get()
            ->map(function ($item) {
                return [
                    'id' => $item->id,
                    'nama' => $item->nama,
                    'jabatan' => $item->jabatan,
                    'foto' => $item->foto_path ? MediaStorage::url($item->foto_path) : null,
                    'sort_order' => $item->sort_order,
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * POST /api/perangkat-desa (admin)
     * Menambahkan perangkat desa baru.
     */
    public function store(Request $request)
    {
        $request->validate([
            'nama' => ['required', 'string', 'min:3', 'max:100'],
            'jabatan' => ['required', 'string', 'min:2', 'max:100'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'foto' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'nama.required' => 'Nama perangkat desa wajib diisi.',
            'nama.string' => 'Nama harus berupa teks.',
            'nama.min' => 'Nama minimal 3 karakter.',
            'nama.max' => 'Nama maksimal 100 karakter.',
            'jabatan.required' => 'Jabatan wajib diisi.',
            'jabatan.string' => 'Jabatan harus berupa teks.',
            'jabatan.min' => 'Jabatan minimal 2 karakter.',
            'jabatan.max' => 'Jabatan maksimal 100 karakter.',
            'sort_order.integer' => 'Urutan harus berupa angka bulat.',
            'sort_order.min' => 'Urutan minimal 0.',
            'sort_order.max' => 'Urutan maksimal 9999.',
            'foto.file' => 'File yang diunggah tidak valid.',
            'foto.image' => 'File harus berupa gambar.',
            'foto.mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
            'foto.max' => 'Ukuran gambar maksimal 2 MB.',
        ]);

        $fotoPath = null;
        if ($request->hasFile('foto')) {
            $filename = ImageOptimizer::processAndSave($request->file('foto'), 'perangkat');
            $fotoPath = '/uploads/'.$filename;
        }

        $maxSort = PerangkatDesa::max('sort_order') ?? 0;
        $sortOrder = $request->filled('sort_order')
            ? (int) $request->input('sort_order')
            : ($maxSort + 1);

        $item = PerangkatDesa::create([
            'nama' => $request->input('nama'),
            'jabatan' => $request->input('jabatan'),
            'foto_path' => $fotoPath,
            'sort_order' => $sortOrder,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Perangkat desa berhasil ditambahkan.',
            'data' => [
                'id' => $item->id,
                'nama' => $item->nama,
                'jabatan' => $item->jabatan,
                'foto' => $item->foto_path ? MediaStorage::url($item->foto_path) : null,
                'sort_order' => $item->sort_order,
            ],
        ], 201);
    }

    /**
     * POST /api/perangkat-desa/{id} (admin)
     * Mengubah data perangkat desa.
     */
    public function update(Request $request, $id)
    {
        $item = PerangkatDesa::find($id);
        if (! $item) {
            return response()->json(['status' => 'error', 'message' => 'Data perangkat desa tidak ditemukan.'], 404);
        }

        $request->validate([
            'nama' => ['required', 'string', 'min:3', 'max:100'],
            'jabatan' => ['required', 'string', 'min:2', 'max:100'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'foto' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'hapus_foto' => ['nullable', 'boolean'],
        ], [
            'nama.required' => 'Nama perangkat desa wajib diisi.',
            'nama.string' => 'Nama harus berupa teks.',
            'nama.min' => 'Nama minimal 3 karakter.',
            'nama.max' => 'Nama maksimal 100 karakter.',
            'jabatan.required' => 'Jabatan wajib diisi.',
            'jabatan.string' => 'Jabatan harus berupa teks.',
            'jabatan.min' => 'Jabatan minimal 2 karakter.',
            'jabatan.max' => 'Jabatan maksimal 100 karakter.',
            'sort_order.integer' => 'Urutan harus berupa angka bulat.',
            'sort_order.min' => 'Urutan minimal 0.',
            'sort_order.max' => 'Urutan maksimal 9999.',
            'foto.file' => 'File yang diunggah tidak valid.',
            'foto.image' => 'File harus berupa gambar.',
            'foto.mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
            'foto.max' => 'Ukuran gambar maksimal 2 MB.',
            'hapus_foto.boolean' => 'Parameter hapus_foto harus berupa boolean.',
        ]);

        if ($request->hasFile('foto')) {
            $filename = ImageOptimizer::processAndSave($request->file('foto'), 'perangkat');
            $oldPath = $item->foto_path;
            $item->foto_path = '/uploads/'.$filename;
            if ($oldPath) {
                MediaStorage::delete($oldPath);
            }
        } elseif ($request->boolean('hapus_foto') && $item->foto_path) {
            MediaStorage::delete($item->foto_path);
            $item->foto_path = null;
        }

        $item->nama = $request->input('nama');
        $item->jabatan = $request->input('jabatan');
        if ($request->filled('sort_order')) {
            $item->sort_order = (int) $request->input('sort_order');
        }
        $item->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Data perangkat desa berhasil diperbarui.',
            'data' => [
                'id' => $item->id,
                'nama' => $item->nama,
                'jabatan' => $item->jabatan,
                'foto' => $item->foto_path ? MediaStorage::url($item->foto_path) : null,
                'sort_order' => $item->sort_order,
            ],
        ]);
    }

    /**
     * DELETE /api/perangkat-desa/{id} (admin)
     * Menghapus perangkat desa beserta file foto.
     */
    public function destroy(Request $request, $id)
    {
        $item = PerangkatDesa::find($id);
        if (! $item) {
            return response()->json(['status' => 'error', 'message' => 'Data perangkat desa tidak ditemukan.'], 404);
        }

        if ($item->foto_path) {
            MediaStorage::delete($item->foto_path);
        }

        $item->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Perangkat desa berhasil dihapus.',
        ]);
    }
}
