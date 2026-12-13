<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The last configuration a member used for one report and format. */
class ExportPreference extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }
}
