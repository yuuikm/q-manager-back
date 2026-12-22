<?php

namespace App\Events;

use App\Models\DocumentPurchase;
use Illuminate\Foundation\Events\Dispatchable;

class DocumentPurchaseSubmitted
{
    use Dispatchable;

    public function __construct(public readonly DocumentPurchase $purchase)
    {
    }
}
