<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Bundle extends Model
{
    public const LOCKABLE = ['short_description', 'long_description', 'image_url', 'meta_title', 'meta_description'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'locked_fields' => 'array'];
    }

    public function products()
    {
        return $this->belongsToMany(Product::class)->withPivot('position')->orderByPivot('position');
    }
}
