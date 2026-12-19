<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappMessage extends Model
{
    protected $fillable = ['sale_invoice_id', 'customer_id', 'phone', 'message', 'provider', 'status', 'response', 'attempts', 'sent_at'];

    protected $casts = ['response' => 'array', 'sent_at' => 'datetime'];
}
