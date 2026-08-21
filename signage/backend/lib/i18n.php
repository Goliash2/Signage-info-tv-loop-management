<?php
// backend/lib/i18n.php
// Minimal translation layer - no dependencies, no compiled catalogues.
//
// A language file returns ['strings' => [...], 'plural' => callable]. The
// plural callable maps a count onto a category name, because the categories
// differ by language: English has one/other, Czech has one/few/other.

require_once __DIR__ . '/../conf/conf.php';

const I18N_FALLBACK_LOCALE = 'en';

/**
 * Load a language file, or null when there is no such locale.
 */
function loadLocale($locale) {
    static $cache = [];

    if (array_key_exists($locale, $cache)) {
        return $cache[$locale];
    }

    // Restrict the name: it becomes part of a filesystem path.
    if (!preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string)$locale)) {
        return $cache[$locale] = null;
    }

    $file = __DIR__ . '/../lang/' . $locale . '.php';
    $cache[$locale] = is_file($file) ? require $file : null;

    return $cache[$locale];
}

/**
 * The active locale, falling back to English when the configured one is
 * missing so a typo shows untranslated text rather than a blank page.
 */
function currentLocale() {
    static $locale = null;

    if ($locale === null) {
        $configured = getAppConfig()['locale'];
        $locale = loadLocale($configured) !== null ? $configured : I18N_FALLBACK_LOCALE;
    }

    return $locale;
}

/**
 * Translate a key. Extra arguments are substituted for {0}, {1}, ...
 *
 * An unknown key returns the key itself: a missing translation is then
 * obvious on screen instead of rendering as an empty string.
 */
function t($key, ...$args) {
    $catalogue = loadLocale(currentLocale());
    $string = $catalogue['strings'][$key] ?? null;

    if ($string === null && currentLocale() !== I18N_FALLBACK_LOCALE) {
        $fallback = loadLocale(I18N_FALLBACK_LOCALE);
        $string = $fallback['strings'][$key] ?? null;
    }

    if ($string === null) {
        return $key;
    }

    foreach ($args as $i => $value) {
        $string = str_replace('{' . $i . '}', (string)$value, $string);
    }

    return $string;
}

/**
 * Translate a counted noun. The key holds an array of plural categories:
 *
 *     'items.count' => ['one' => '{0} item', 'other' => '{0} items'],
 *
 * {0} is the count itself.
 */
function tn($key, $count, ...$args) {
    $catalogue = loadLocale(currentLocale());
    $forms = $catalogue['strings'][$key] ?? null;
    $rule = $catalogue['plural'] ?? null;

    if (!is_array($forms)) {
        $fallback = loadLocale(I18N_FALLBACK_LOCALE);
        $forms = $fallback['strings'][$key] ?? null;
        $rule = $fallback['plural'] ?? null;
        if (!is_array($forms)) {
            return $key;
        }
    }

    $category = $rule ? $rule($count) : ($count === 1 ? 'one' : 'other');
    $string = $forms[$category] ?? $forms['other'] ?? reset($forms);

    $string = str_replace('{0}', (string)$count, $string);
    foreach ($args as $i => $value) {
        $string = str_replace('{' . ($i + 1) . '}', (string)$value, $string);
    }

    return $string;
}

/**
 * The raw plural forms of a key, placeholders left intact.
 *
 * For counts the browser computes itself. tn() substitutes {0} immediately,
 * which is wrong here: the page needs the template, not one rendered example.
 *
 * @return array<string,string> category => template
 */
function pluralForms($key) {
    $catalogue = loadLocale(currentLocale());
    $forms = $catalogue['strings'][$key] ?? null;

    if (!is_array($forms)) {
        $fallback = loadLocale(I18N_FALLBACK_LOCALE);
        $forms = $fallback['strings'][$key] ?? null;
    }

    return is_array($forms) ? $forms : ['other' => $key];
}

/**
 * HTML-escaped translation, for use directly in templates.
 */
function te($key, ...$args) {
    return htmlspecialchars(t($key, ...$args), ENT_QUOTES);
}

/**
 * The keys a page's JavaScript needs, as a JSON object.
 *
 * Browser-side strings cannot call t(), so the page hands its script exactly
 * the subset it uses rather than shipping the whole catalogue.
 */
function jsStrings(array $keys) {
    $out = [];
    foreach ($keys as $key) {
        $out[$key] = t($key);
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE);
}

/**
 * Locales that ship with this installation, as code => native name.
 */
function availableLocales() {
    $locales = [];
    foreach (glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
        $code = basename($file, '.php');
        $catalogue = loadLocale($code);
        if ($catalogue !== null) {
            $locales[$code] = $catalogue['name'] ?? $code;
        }
    }
    return $locales;
}
