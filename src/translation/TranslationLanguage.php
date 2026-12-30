<?php
declare(strict_types=1);
namespace FAS\Translation;

final class TranslationLanguage
{
    public const OPTIONS = [
        'en'=>'English', 'es'=>'Español', 'fr'=>'Français', 'de'=>'Deutsch',
        'pt'=>'Português', 'it'=>'Italiano', 'nl'=>'Nederlands', 'pl'=>'Polski',
        'ja'=>'日本語', 'zh-CN'=>'简体中文', 'zh-TW'=>'繁體中文',
    ];

    public static function choose(array $settings, array $query, array $server): string
    {
        if (($settings['api_key'] ?? '')==='') return 'en';
        // Explicit English always wins over browser preference; invalid input never invokes an API.
        if (array_key_exists('lang',$query)) {
            $requested=$query['lang'];
            return is_string($requested) && isset(self::OPTIONS[$requested]) ? $requested : 'en';
        }
        return 'en';
    }

    /** Browser preference may preselect the form, never cause a billed request. */
    public static function suggest(array $settings,array $query,array $server): string
    {
        if (($settings['api_key'] ?? '')==='' || array_key_exists('lang',$query) || empty($settings['auto_detect'])) {
            return self::choose($settings,$query,$server);
        }
        $header=$server['HTTP_ACCEPT_LANGUAGE'] ?? '';
        if (!is_string($header) || strlen($header)>1024) return 'en';
        $best='en'; $bestQ=-1.0;
        foreach (explode(',',$header) as $candidate) {
            if (!preg_match('/^\s*([A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)(?:\s*;\s*q=(0(?:\.[0-9]{1,3})?|1(?:\.0{1,3})?))?\s*$/D',$candidate,$m)) continue;
            $quality=isset($m[2]) ? (float)$m[2] : 1.0;
            if ($quality<=0 || $quality<=$bestQ) continue;
            $value=strtolower($m[1]);
            $primary=explode('-',$value)[0];
            $lang=$primary==='zh' ? (preg_match('/(?:^|-)(?:tw|hk|mo|hant)(?:-|$)/',$value)?'zh-TW':'zh-CN') : $primary;
            if (isset(self::OPTIONS[$lang])) { $best=$lang; $bestQ=$quality; }
        }
        return $best;
    }
}
