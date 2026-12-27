<?php
/**
 * Corrects stored beach copy at render time, without touching the database.
 *
 * Generated descriptions, packing lists and tips make lifeguard claims that
 * contradict each other and the record ("seasonal lifeguards", "No lifeguards
 * are present", "lifeguards on duty"). This removes the claim, keeps the rest
 * of the sentence when it can, and otherwise replaces that sentence with a
 * neutral one. It also drops wording that promises safe swimming.
 *
 * Advice ("confirm whether lifeguards are on duty") is left alone.
 */

if (defined('BEACH_PROSE_INCLUDED')) {
    return;
}
define('BEACH_PROSE_INCLUDED', true);

/**
 * @param string $status beachAmenityStatus($beach, 'lifeguard')
 */
function beachReconcileProse(string $text, string $status): string
{
    $text = beachSoftenSafetyClaims($text);
    if (!preg_match('/lifeguard|salvavidas/iu', $text)) {
        return $text;
    }

    // "chaleco salvavidas" is a life vest, not a lifeguard.
    $text = preg_replace('/\b((?:chalecos?|flotador(?:es)?|aros?|botes?|balsas?|boyas?|equipos?)\s+)salvavidas\b/iu', '$1salva' . "\x01" . 'vidas', $text) ?? $text;

    $blocks = 'p|li|ul|ol|h[1-6]|div';
    if (preg_match('#<(?:' . $blocks . ')\b#i', $text)) {
        $text = preg_replace_callback(
            '#(<(' . $blocks . ')\b[^>]*>)((?:(?!</?(?:' . $blocks . ')\b).)+)#isu',
            static fn(array $m): string => $m[1] . beachReconcileBlock($m[3], $status, $m[2][0] === 'h' || $m[2][0] === 'H'),
            $text
        ) ?? $text;
    } else {
        $text = beachReconcileBlock($text, $status, false);
    }
    return str_replace("\x01", '', $text);
}

/** One paragraph, list item, heading or plain string. */
function beachReconcileBlock(string $block, string $status, bool $heading): string
{
    if (!preg_match('/lifeguard|salvavidas/iu', $block)
        || ($heading && preg_match('/^\W*(?:lifeguards?|salvavidas)\W*$/iu', strip_tags($block)))) {
        return $block;
    }

    $parts = preg_split('/((?<=[.!?])(?:<\/(?:strong|em|b|i)>)*\s+(?=(?:<\w+[^>]*>)*[\p{Lu}\d¿¡"“])|\s*(?:<br\s*\/?>|\n|•)\s*)/u', $block, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $block;
    }
    $out = '';
    $said = [];
    for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
        $sentence = $parts[$i];
        foreach (['en' => '/lifeguard/iu', 'es' => '/\bsalvavidas\b/iu'] as $lang => $term) {
            if (preg_match($term, $sentence)) {
                $sentence = beachReconcileSentence($sentence, $status, $lang, $term);
            }
        }
        $plain = trim(strip_tags($sentence), " .\n");
        $changed = $sentence !== $parts[$i];
        if ($changed && ($plain === '' || isset($said[$plain]))) {
            continue; // nothing left, or the neutral sentence is already there
        }
        if ($changed) {
            $said[$plain] = true;
        }
        $out .= ($i > 0 ? $parts[$i - 1] : '') . $sentence;
    }

    foreach (['strong', 'em', 'b', 'i'] as $tag) {
        if (preg_match_all("#<{$tag}\\b#i", $out) !== preg_match_all("#</{$tag}>#i", $out)) {
            return strip_tags($out, '<br>');
        }
    }
    return $out;
}

/** Vocabulary for one language. NP is the lifeguard noun phrase, tags included. */
function beachLifeguardGrammar(string $lang): array
{
    static $built = [];
    if (isset($built[$lang])) {
        return $built[$lang];
    }
    $g = $lang === 'es' ? [
        'core' => '(?:(?:los|las|servicios? de|personal de|cobertura de|puestos? de|torres? de)\s+)*salvavidas(?:\s+(?:de (?:temporada|turno|servicio|guardia)|en (?:servicio|turno|temporada)|certificados|capacitados|profesionales|entrenados|estacionales|a tiempo completo|todo el año|los fines de semana))*',
        'clause' => '(?:así|por|esta|este|el|la|se|su|lo|que|pero|ya|donde|mientras|nada|nade|hace|haciendo|ideal|perfecta|siempre|nunca|ten|hay|es|está|toma|mantén|visitantes)\b',
        'intro' => '(?:\b(?:con|como|incluye[n]?|incluyendo|ofrece[n]?|ofreciendo|tiene[n]?|hay|presenta[n]?|son|de)\s+|[:—–]\s+)',
        'with' => 'con',
        'and' => '(?:y|e|o|ni|&amp;|&)',
        'none' => '(?:sin|no hay|ni)',
        'none_join' => '(?:ni|o)',
        'joined' => ['sin', 'ni', 'y sin', 'pero sin', 'y no hay', 'pero no hay'],
        'absent' => '(?:no\s+(?:hay|existen?|cuenta\s+con|tiene|dispone\s+de)|sin)\s+NP(?:\s+(?:presentes?|disponibles?|aquí|en\s+(?:esta|la)\s+playa|en\s+el\s+lugar))*',
        'absent_after' => 'NP\s+no\s+(?:están|está|se\s+encuentran|suelen\s+estar)\s+(?:presentes?|disponibles?|en\s+servicio|de\s+turno)',
        'before' => 'y|pero|porque|ya que|pues|que',
        'conditional' => '/\b(?:si|cuando|donde)\s+(?:no\s+hay\s+)?$/iu',
        'advice' => '/\b(?:confirma\w*|verifica\w*|consulta\w*|pregunta\w*|sigue|obedece|respeta|si|cuando|según|depende)\b[^.]*\bsalvavidas\b|\b(?:instrucciones|disponibilidad|indicaciones|horarios?)\b[^.]*\bsalvavidas\b|se indica servicio de salvavidas|\bsalvavidas\b[^.]*\bconfírmalo\b/iu',
        'live' => '^NP\s+(?:están|está|se\s+encuentran)\b|\bhay\s+NP(?:\s+disponibles?)?\s*(?:[.;!]|$)',
        'qualifier' => '/\b(salvavidas)(?:\s+(?:de (?:turno|servicio|guardia)|en (?:servicio|turno)|a tiempo completo|todo el año))+/iu',
        'adjective' => null,
        'unconfirmed' => 'no se ha confirmado servicio de salvavidas',
        'listed_absent' => 'se indica servicio de salvavidas, pero hay que confirmarlo al llegar',
        'listed' => 'se indica servicio de salvavidas; confírmalo al llegar',
    ] : [
        'core' => '(?:(?:seasonal|on-duty|full-time|part-time|daily|professional|trained|certified|attentive|posted|regular|year-round|weekend|enhanced|dedicated|municipal)\s+)*lifeguards?(?:\s+(?:on[ -]duty|on[ -]site|service|services|coverage|stations?|stands?|towers?|patrols?|on weekends|in season|seasonally|year-round|daily))*',
        'clause' => '(?:so|it|its|they|you|we|this|that|these|the beach|which|where|while|but|making|swim|swimmers|always|be|stay|exercise|use|preserving|as|because|since|never|there|please|visitors|families|parents|take|keep|watch|yet|not)\b',
        'intro' => '(?:\b(?:with|including|includes?|has|have|offers?|offering|provides?|providing|like|features?|featuring|are|and)\s+|[:—–]\s+)',
        'with' => 'with',
        'and' => '(?:and|or|plus|&amp;|&)',
        'none' => '(?:no|without)',
        'none_join' => '(?:or|nor)',
        'joined' => ['with no', 'and no', 'or no', 'but no', 'without', 'and without'],
        'absent' => '(?:(?:there\s+(?:is|are)|(?:this|the)\s+beach\s+has|it\s+has|we\s+have)\s+)?(?:currently\s+)?no\s+NP(?:\s+(?:is|are|present|available|stationed|here|on[ -]duty|on[ -]site|at\s+this\s+beach))*',
        'absent_after' => 'NP\s+(?:are|is)(?:n[\'’]t|\s+not)\s+(?:always\s+|usually\s+|typically\s+)?(?:present|available|on[ -]duty|stationed|provided)(?:\s+here)?',
        'before' => 'and|but|because|since|as',
        'conditional' => '/\b(?:if|when|where|whether|unless)\s+(?:there\s+(?:is|are)\s+)?$/iu',
        'advice' => '/\b(?:confirm|verify|ask|check\s+(?:whether|if|with|for)|follow|obey|heed|listen\s+to|whether|when|if|unless|until|depends?\s+on)\b[^.]*\blifeguard|\blifeguard\w*\s+(?:availability|instructions?|hours|schedules?|advice|coverage\s+is\s+not|service\s+is\s+listed)/iu',
        'live' => '^NP\s+(?:is|are|will\s+be)\s+(?:always\s+|usually\s+|typically\s+)?(?:on|present|available|stationed|there)\b',
        'qualifier' => '/\b(?:on-duty|full-time|attentive|daily|year-round)\s+(lifeguards?)|\b(lifeguards?)(?:\s+(?:on[ -]duty|on[ -]site|daily|year-round))+/iu',
        'adjective' => '/\blifeguard(?:ed|-\w+)\s+/iu',
        'unconfirmed' => 'lifeguard coverage is not confirmed',
        'listed_absent' => 'lifeguard service is listed but needs confirming on arrival',
        'listed' => 'lifeguard service is listed; confirm it when you arrive',
    ];
    $core = $g['core'];
    $np = "(?:<strong>\\s*{$core}\\s*</strong>|<em>\\s*{$core}\\s*</em>|<b>\\s*{$core}\\s*</b>|\\b{$core})";
    foreach (['absent', 'absent_after', 'live'] as $key) {
        $g[$key] = str_replace('NP', $np, $g[$key]);
    }
    return $built[$lang] = $g + ['np' => $np];
}

function beachReconcileSentence(string $s, string $status, string $lang, string $term): string
{
    $g = beachLifeguardGrammar($lang);
    ['np' => $np, 'clause' => $clause, 'and' => $and, 'intro' => $intro, 'none' => $none] = $g;
    $listed = $status === 'listed';
    $original = $s;
    $upper = static fn(string $x): string => preg_replace_callback('/^((?:<[^>]+>|[\s"“¿¡])*)(\p{Ll})/u', static fn($m) => $m[1] . mb_strtoupper($m[2]), $x) ?? $x;
    $whole = static fn(string $clauseText): string => $upper($clauseText) . (preg_match('/[.!?]\s*(?:<\/\w+>)*$/u', $original) ? '.' : '');
    $sub = static function (string $pattern, string $to) use (&$s): void {
        $s = preg_replace('#' . $pattern . '#iu', $to, $s) ?? $s;
    };

    // "No lifeguards": the record never says a lifeguard is absent.
    $sub("\\b({$none})\\s+{$np},\\s+(?!{$clause})(?:{$and}\\s+)?", '$1 ');
    $sub("\\b({$none})\\s+{$np}\\s+{$g['none_join']}\\s+", '$1 ');
    if (!preg_match($g['conditional'], strstr(preg_replace('#' . $np . '#iu', "\x02", $s, 1) ?? '', "\x02", true) ?: '')) {
        $joined = implode('|', array_map(static fn($j) => str_replace(' ', '\s+', $j), $g['joined']));
        $sub("(?<=[\\p{L}>)]),?\\s+(?:{$joined})\\s+{$np}(?=\\s*(?:[.,;!)]|$))", '');
        $clauseText = $listed ? $g['listed_absent'] : $g['unconfirmed'];
        $s = preg_replace_callback(
            "#(^|[,;:—–]\\s+|\\b(?:{$g['before']})\\s+|^(?:<\\w+>)+)({$g['absent']}|{$g['absent_after']})#iu",
            static function (array $m) use ($clauseText, $upper): string {
                $open = preg_match('#^<(strong|em|b)>#i', $m[2], $t) || preg_match('#\s<(strong|em|b)>#i', $m[2], $t);
                $body = trim(strip_tags($m[1])) === '' ? $upper($clauseText) : $clauseText;
                return $m[1] . ($open ? "<{$t[1]}>{$body}</{$t[1]}>" : $body);
            },
            $s
        ) ?? $s;
    }

    if (preg_match($term, $s) && !preg_match($g['advice'], $s) && !str_contains(mb_strtolower($s), $g['unconfirmed'])
        && !str_contains(mb_strtolower($s), $g['listed_absent'])) {
        if (preg_match("#(?:{$g['absent']})#iu", $s)) {
            return $whole($listed ? $g['listed'] : $g['unconfirmed']);
        }
        // "No facilities, lifeguards, or parking" denies the lifeguard from afar.
        $denied = (bool) preg_match("#\\b{$none}\\s[^.;:—–]*?(?:,|\\s{$and})\\s+{$np}#iu", $s);
        if ($listed && !$denied) {
            // Presence is supported, "on duty" is not.
            if (preg_match("#{$g['live']}#iu", $s)) {
                return $whole($g['listed']);
            }
            $s = preg_replace($g['qualifier'], '$1$2', $s) ?? $s;
        } else {
            if ($g['adjective'] !== null) {
                $s = preg_replace($g['adjective'], '', $s) ?? $s;
            }
            $sub("({$intro}){$np},\\s+(?!{$clause})(?:{$and}\\s+)?", '$1');
            $sub("({$intro}){$np}\\s+{$and}\\s+(?!{$clause})", '$1');
            $sub(",\\s+{$np}(?=,)", '');
            $sub(",\\s+{$np}(?=\\s+{$and}\\s)", '');
            // "restrooms, showers, and lifeguards" → "restrooms and showers"
            $s = preg_replace_callback("#(,\\s+[^,.;]+)?(,?)\\s+({$and})\\s+{$np}#iu", static function (array $m): string {
                return $m[1] === '' ? '' : ' ' . $m[3] . ' ' . ltrim($m[1], ', ');
            }, $s) ?? $s;
            $sub("\\s+{$g['with']}\\s+{$np}(?=\\s*(?:[,.;:!)]|<|$)|\\s+(?:making|that|where|haciendo|que|donde)\\b)", '');
            $sub("^{$np},\\s+(?!{$clause})", '');
            $sub("^{$np}\\s+{$and}\\s+", '');
            if (preg_match($term, $s)) {
                return $whole($g['unconfirmed']);
            }
        }
    }
    if ($s === $original) {
        return $s;
    }

    $s = preg_replace(['#<(strong|em|b|i)>\s*</\1>#i', '/[ \t]{2,}/', '/\s+([,.;!])/u', '/,\s*([.;!])/u'], ['', ' ', '$1', '$1'], $s) ?? $s;
    // Two items left: "restrooms, or vendors" → "restrooms or vendors".
    $pair = substr_count($s, ',') === 1 ? '/(),\s+(and|or|y|o|ni)\s/iu'
        : '/(\b(?:no|without|with|includ\w+|featur\w+|sin|con|incluye\w*)\s+[^,.;]+),\s+(and|or|y|o|ni)\s(?=[^,.;]+(?:[.;]|$))/iu';
    $s = preg_replace($pair, '$1 $2 ', $s) ?? $s;
    return preg_match('/^(?:<[^>]+>|\s)*\p{Lu}/u', $original) ? $upper($s) : $s;
}

/**
 * Turn "safe for swimming" style promises into conditional wording. Questions,
 * conditions and negatives ("not safe for swimming") are left alone.
 */
function beachSoftenSafetyClaims(string $text): string
{
    if (!preg_match('/\bsafe|\bsegur[oa]/iu', $text)) {
        return $text;
    }
    $guarded = static function (string $pattern, callable $replace) use (&$text): void {
        $text = preg_replace_callback($pattern, static function (array $m) use (&$text, $replace): string {
            $before = mb_strtolower(mb_strcut(substr($text, 0, $m[0][1]), max(0, $m[0][1] - 24)));
            if (preg_match('/\b(?:not|never|whether|if|is it|only|un|no|nunca|si|es|más)\s+(?:\w+\s+)?$|n[\'’]t\s+(?:\w+\s+)?$/u', $before)) {
                // "es segura para nadar" is itself the claim in Spanish.
                if (!preg_match('/(?<!no )\bes\s+$/u', $before)) {
                    return $m[0][0];
                }
            }
            return $replace(array_column($m, 0));
        }, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;
    };
    $guarded('/\b(?:(?:perfectly|completely|generally|always|very|relatively|especially|quite)\s+)?safe\s+(?:for|to)\s+(swim(?:ming)?|kids|children|toddlers|families|little ones)\b/iu',
        static fn(array $m): string => str_starts_with(mb_strtolower($m[1]), 'swim')
            ? 'suitable for swimming when conditions are calm'
            : 'suited to ' . $m[1] . ' when conditions are calm');
    $guarded('/\b(?:muy\s+|perfectamente\s+|completamente\s+)?segur([oa]s?)\s+para\s+(nadar|bañarse|niños|los niños|familias|toda la familia)\b/iu',
        static fn(array $m): string => 'adecuad' . $m[1] . ' para ' . $m[2] . ' cuando el mar está en calma');
    $guarded('/\bsafe,?\s+(swimming)\b/iu', static fn(array $m): string => $m[1]);
    $guarded('/\b(nataci[oó]n|baño)\s+segur[oa]\b/iu', static fn(array $m): string => $m[1]);
    return $text;
}
