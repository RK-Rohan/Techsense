<?php

namespace App;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TermsCondition extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = ['description'];

    protected $casts = [
        'tc_line' => 'json',
    ];

    public function tcTransactions()
    {
        return $this->hasMany(TcTransaction::class, 'tc_id');
    }
}
