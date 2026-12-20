<?php

namespace Ahmed3bead\Settings\Tests\Models;

use Ahmed3bead\Settings\HasSettings;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasSettings;

    protected $guarded = [];
}
