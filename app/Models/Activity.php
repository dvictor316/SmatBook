<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\TenantScoped;

class Activity extends Model
{
    use HasFactory, TenantScoped;

    // Allow these fields to be filled by the database
    protected $fillable = [
        'sale_id',
        'user_id',
        'company_id',
        'branch_id',
        'branch_name',
        'description'
    ];


    public function activities()
    {
        return $this->hasMany(Activity::class)->latest();
    }
    
    /**
     * It is also helpful to have the user who owns the sale
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Link activity back to the Sale
     */
    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }
}
