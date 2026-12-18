<?php

/*
 * Utility tariffs of the house, taken from the supplier invoices (prices without VAT).
 * Each service keeps a list of price versions ('from' = first day the prices apply);
 * when a new invoice brings new prices, add a version instead of editing an old one.
 * reading_window: days of the month to send the meter reading to the supplier (avoids estimated bills).
 */
return [
    'electricity' => [
        'supplier' => 'Galp - Plano Combina',
        // the prices below are of this supplier; an invoice of another one is flagged (send it to update the rules)
        'supplier_key' => 'galp',
        'reading_window' => [20, 22],
        'unit' => 'kWh',
        // each invoice closes on the same day of the month as the previous one
        'cycle_months' => 1,
        // days from the end of the period to the direct debit (used until an invoice with its own date is imported)
        'debit_after_days' => 24,
        'versions' => [
            [
                'from' => '2026-09-25',
                'power_kva' => 4.6,
                'power_day' => ['commercial' => 0.1439, 'access' => 0.2291],
                'energy_kwh' => ['commercial' => 0.0954, 'access' => 0.0607],
                'dgeg_month' => 0.07,
                'cav_month' => 2.85,
                'iec_kwh' => 0.001,
                'reduced_vat_kwh_per_30_days' => 200,
            ],
        ],
    ],

    'gas' => [
        'supplier' => 'CUR Gás Natural - Escalão 2',
        'supplier_key' => 'cur',
        'reading_window' => [2, 4],
        'unit' => 'm³',
        'cycle_months' => 1,
        'debit_after_days' => 31,
        // m³ -> kWh; changes every month, the last invoice value is used for estimates
        'conversion_factor' => 11.386345,
        'versions' => [
            [
                'from' => '2026-01-01',
                'fixed_day' => ['commercial' => 0.0801, 'access' => 0.0497],
                'energy_kwh' => ['commercial' => 0.02108, 'access' => 0.03902],
                'isp_ciec_kwh' => 0.0011052,
                'isp_co2_kwh' => 0.014148,
                'subsoil_day' => 0.00643308,
                'subsoil_kwh' => 0.0055263,
            ],
            [
                'from' => '2026-10-01',
                'fixed_day' => ['commercial' => 0.0863, 'access' => 0.0515],
                'energy_kwh' => ['commercial' => 0.024045, 'access' => 0.039855],
                'isp_ciec_kwh' => 0.0011052,
                'isp_co2_kwh' => 0.014148,
                'subsoil_day' => 0.00643308,
                'subsoil_kwh' => 0.0055263,
            ],
        ],
    ],

    'water' => [
        'supplier' => 'Águas de S. João - Doméstico',
        'supplier_key' => 'aguas-sjoao',
        'reading_window' => [8, 14],
        'unit' => 'm³',
        'cycle_months' => 2,
        'debit_after_days' => 30,
        'versions' => [
            [
                'from' => '2026-01-01',
                // tier limits in m³ per 30 days; the price above 25 m³ is not on the invoices yet
                'tiers' => [5, 15, 25],
                'water_m3' => [0.598, 1.4952, 3.047],
                'sanitation_m3' => [0.5113, 1.2783, 2.6052],
                // printed as 0,1362, but the amounts only match with more decimals (62 days = 8,45 €)
                'water_day' => 0.13625,
                'sanitation_day' => 0.0854,
                'rsu_day' => 0.0662,
                'rsu_m3' => 1.2081,
                'trh_water_m3' => 0.0721,
                'trh_wastewater_m3' => 0.0528,
                'tgr_m3' => 0.2376,
            ],
        ],
    ],
];
