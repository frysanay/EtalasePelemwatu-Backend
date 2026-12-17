<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class WargaAkunController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query()->where('role', 'warga');

        if ($request->filled('q')) {
            $search = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $request->input('q'));
            $query->where(function ($query) use ($search) {
                $query->whereRaw('LOWER(name) LIKE LOWER(?) ESCAPE ?', ["%{$search}%", '\\'])
                    ->orWhereRaw('LOWER(phone) LIKE LOWER(?) ESCAPE ?', ["%{$search}%", '\\'])
                    ->orWhereRaw('LOWER(email) LIKE LOWER(?) ESCAPE ?', ["%{$search}%", '\\']);
            });
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15);

        $data = $paginator->getCollection()->map(function (User $user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'email_verified' => $user->email_verified_at !== null,
                'created_at' => $user->created_at->format('Y-m-d'),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
