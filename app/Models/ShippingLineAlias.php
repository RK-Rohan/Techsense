<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingLineAlias extends Model
{
    protected $fillable = ['business_id', 'shipping_line_id', 'alias', 'normalized_alias'];

    public static function normalize($name)
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/\blimited\b/u', 'ltd', $name);
        return preg_replace('/[^\pL\pN]+/u', '', $name);
    }

    public function shippingLine()
    {
        return $this->belongsTo(\App\ShippingLine::class);
    }
}
