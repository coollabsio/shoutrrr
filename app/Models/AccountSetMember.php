<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\StoresDatesInUtc;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property string $id
 * @property string $account_set_id
 * @property string $connected_account_id
 */
class AccountSetMember extends Pivot
{
    use HasUuids, StoresDatesInUtc;

    public $incrementing = false;

    protected $table = 'account_set_members';
}
