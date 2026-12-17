<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Potensi extends Model
{
    use HasFactory;

    /** Status yang tampil di halaman publik. */
    public const STATUS_PUBLIK = ['approved'];

    protected $table = 'potensi';

    protected $fillable = [
        'user_id',
        'category_id',
        'name',
        'owner_name',
        'whatsapp',
        'email',
        'address',
        'description',
        'location',
        'jenis',
        'jam_operasional',
        'status',
        'latitude',
        'longitude',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'warga_seen_review_at',
        'deletion_requested_at',
    ];

    protected $casts = [
        'warga_seen_review_at' => 'datetime',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function images()
    {
        return $this->hasMany(PotensiImage::class, 'potensi_id');
    }
}
