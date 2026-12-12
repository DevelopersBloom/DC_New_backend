<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Order numbering (orders.num)
    |--------------------------------------------------------------------------
    |
    | Each prefix has its own counter in the document_sequences table. These are
    | the NEXT numbers to issue when that table is first filled (the migration
    | stores them as last_value = start - 1 and never overwrites a counter that
    | already exists). Older orders with bigger numbers are not looked at.
    |
    | IN    cash in              T-IN   bank in
    | OUT   cash out / cost_out  T-OUT  bank out / cost_out
    |
    */

    'numbering' => [
        'start' => [
            'IN'    => (int) env('ORDER_NUM_START_IN', 124),
            'OUT'   => (int) env('ORDER_NUM_START_OUT', 31),
            'T-IN'  => (int) env('ORDER_NUM_START_T_IN', 421),
            'T-OUT' => (int) env('ORDER_NUM_START_T_OUT', 456),
        ],
        'pad_length' => 5,
    ],

];
