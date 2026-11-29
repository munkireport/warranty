<?php

use munkireport\models\MRModel as Eloquent;

class Warranty_model extends Eloquent
{
    protected $table = 'warranty';

    protected $fillable = [
      'serial_number',
      'purchase_date',
      'end_date',
      'status',
      'est_mfg_date',
      'icloud_logged_in',
      'age_years',
      'age_bucket',
      'age_source',
      'age_reference_date',
    ];
}
