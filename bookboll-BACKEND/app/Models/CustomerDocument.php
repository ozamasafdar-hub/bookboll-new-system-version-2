<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerDocument extends Model
{
    // Newly inserted models sign links before Eloquent reloads database defaults.
    protected $attributes = ['generation'=>1];
    protected $fillable = ['kind','source_id','customer_id','reference','snapshot'];
    protected $casts = ['snapshot'=>'array','emailed_at'=>'datetime'];
    protected $hidden = ['snapshot','generation'];

    // Sign only the resource, expiry and current generation. No customer data in the URL.
    public function signature(int $until): string
    {
        return hash_hmac('sha256',"customer-document:{$this->id}:{$this->generation}:$until",config('app.key'));
    }

    public function link(): string
    {
        $until = now()->addDays(30)->timestamp;
        return url("/api/documents/{$this->id}/$until/".$this->signature($until));
    }
}
