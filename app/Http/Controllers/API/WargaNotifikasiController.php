<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Potensi;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WargaNotifikasiController extends Controller
{
    private function requireWarga(Request $request)
    {
        $user = $request->user();
        if (! $user || $user->role !== 'warga') {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
        }

        return null;
    }

    public function index(Request $request)
    {
        if ($err = $this->requireWarga($request)) {
            return $err;
        }

        $userId = $request->user()->id;
        $notifications = Potensi::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['approved', 'rejected'])
            ->whereNotNull('reviewed_at')
            ->orderByDesc('reviewed_at')
            ->limit(10)
            ->get(['id', 'name', 'status', 'rejection_reason', 'reviewed_at', 'warga_seen_review_at'])
            ->map(function (Potensi $potensi) {
                $reviewedAt = Carbon::parse($potensi->reviewed_at);
                $seenAt = $potensi->warga_seen_review_at;
                $notification = [
                    'id' => $potensi->id,
                    'name' => $potensi->name,
                    'status' => $potensi->status,
                    'reviewed_at' => $reviewedAt->toIso8601String(),
                    'unread' => $seenAt === null || $seenAt->lt($reviewedAt),
                ];

                if ($potensi->status === 'rejected') {
                    $notification['rejection_reason'] = $potensi->rejection_reason;
                }

                return $notification;
            });

        return response()->json([
            'status' => 'success',
            'data' => $notifications,
            'meta' => [
                'unread_count' => $this->unreadQuery($userId)->count(),
            ],
        ]);
    }

    public function tandaiDibaca(Request $request)
    {
        if ($err = $this->requireWarga($request)) {
            return $err;
        }

        $userId = $request->user()->id;
        $id = $request->input('id');

        if ($id !== null) {
            if (! is_scalar($id)) {
                return response()->json(['status' => 'error', 'message' => 'Potensi tidak ditemukan.'], 404);
            }

            $potensi = Potensi::query()
                ->where('user_id', $userId)
                ->whereKey($id)
                ->first();

            if (! $potensi) {
                return response()->json(['status' => 'error', 'message' => 'Potensi tidak ditemukan.'], 404);
            }

            $potensi->warga_seen_review_at = now();
            $potensi->save();
        } else {
            $this->unreadQuery($userId)->update(['warga_seen_review_at' => now()]);
        }

        return response()->json([
            'status' => 'success',
            'meta' => [
                'unread_count' => $this->unreadQuery($userId)->count(),
            ],
        ]);
    }

    private function unreadQuery(int $userId)
    {
        return Potensi::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['approved', 'rejected'])
            ->whereNotNull('reviewed_at')
            ->where(function ($query) {
                $query->whereNull('warga_seen_review_at')
                    ->orWhereColumn('warga_seen_review_at', '<', 'reviewed_at');
            });
    }
}
