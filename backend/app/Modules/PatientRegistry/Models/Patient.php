<?php

namespace App\Modules\PatientRegistry\Models;

use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected static function newFactory(): PatientFactory
    {
        return PatientFactory::new();
    }
}
