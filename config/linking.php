<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Projekty, ktorým napojenie na cudziu firmu schvaľuje jej majiteľ
    |--------------------------------------------------------------------------
    |
    | Kľúče produktov oddelené čiarkou. Projekt v zozname musí vedieť
    | spracovať odpoveď 202 so žiadosťou, preto sa sem pridáva až po
    | nasadení jeho klienta (postup v klient-pre-projekty/README.md).
    | Ostatné projekty sa napájajú podľa IČO hneď.
    |
    */

    'approval_products' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LINK_APPROVAL_PRODUCTS', 'samosprava')),
    ))),

    /** Platnosť odkazu v e-maile (dni). */
    'link_ttl_days' => 14,

    /** Najkratší odstup medzi dvoma e-mailmi k tej istej žiadosti (hodiny). */
    'resend_after_hours' => 24,

    /** Po zamietnutí sa tá istá žiadosť znova neposiela (dni). */
    'retry_after_rejection_days' => 7,

    /** Strop e-mailov o žiadostiach jednej firme za deň – poistka proti zahlteniu. */
    'daily_limit_per_organization' => 5,

];
