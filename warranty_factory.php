<?php

/** @var \Illuminate\Database\Eloquent\Factory $factory */
$factory->define(Warranty_model::class, function (Faker\Generator $faker) {

    $purchase_date = $faker->dateTimeThisDecade();
    // Match processor/controller buckets: full years as string ("0","1",…) or "Unknown"
    $age_years = (int) floor((time() - $purchase_date->getTimestamp()) / (365.25 * 24 * 3600));
    $age_bucket = (string) $age_years;

    return [
      'purchase_date' => $purchase_date->format('Y-m-d'),
      'end_date' => date_add(clone $purchase_date, date_interval_create_from_date_string('+4 years'))->format('Y-m-d'),
      'status' => $faker->randomElement([
        'Expired',
        'Supported',
        'Can\'t lookup warranty',
        'No Applecare',
        'Unregistered serialnumber',
        'AppleCare',
        'Limited Warranty',
      ]),
      'est_mfg_date' => $purchase_date->format('Y-m-d'),
      'icloud_logged_in' => $faker->boolean(),
      'age_years' => $age_years,
      'age_bucket' => $age_bucket,
      'age_source' => $faker->randomElement(['applecare_start_date', 'est_mfg_date', 'purchase_date', 'none']),
      'age_reference_date' => $purchase_date->format('Y-m-d'),
    ];
});
