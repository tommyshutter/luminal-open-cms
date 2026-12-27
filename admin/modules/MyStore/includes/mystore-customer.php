<?php
/**
 * MyStore — the buyer's details on an order.
 *
 * @module MyStore
 */
declare(strict_types=1);

if (!function_exists('mystore_clean_customer')) {

    /** Countries this store ships to: settings.ship_countries (ISO-2 list), [] = no restriction. */
    function mystore_ship_countries(array $settings): array {
        $l = array_values(array_filter(array_map(fn($c) => strtoupper(trim((string)$c)), (array)($settings['ship_countries'] ?? [])),
            fn($c) => (bool)preg_match('/^[A-Z]{2}$/', $c)));
        return $l;
    }

    /**
     * The buyer's details as the order keeps them: whitelisted, length-capped strings only.
     * Returns null when the country is outside the store's ship_countries (the order is refused).
     */
    function mystore_clean_customer($raw, array $shipCountries): ?array {
        $raw = is_array($raw) ? $raw : [];
        $a = is_array($raw['address'] ?? null) ? $raw['address'] : [];
        $str = function ($v, int $max): string {
            if (!is_scalar($v)) return '';
            $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v) ?? '';
            return mb_substr(trim($v), 0, $max);
        };
        $country = strtoupper($str($a['country'] ?? $raw['country'] ?? '', 2 + 60));
        if ($country === '' && $shipCountries) $country = in_array('US', $shipCountries, true) ? 'US' : $shipCountries[0];
        if ($shipCountries && !in_array($country, $shipCountries, true)) return null;
        return [
            'name' => $str($raw['name'] ?? '', 100),
            'email' => $str($raw['email'] ?? '', 254),
            'phone' => $str($raw['phone'] ?? '', 40),
            'address' => [
                'street' => $str($a['street'] ?? '', 200), 'street2' => $str($a['street2'] ?? '', 200),
                'city' => $str($a['city'] ?? '', 100), 'state' => $str($a['state'] ?? '', 50),
                'zip' => $str($a['zip'] ?? '', 20), 'country' => $country,
            ],
        ];
    }
}
