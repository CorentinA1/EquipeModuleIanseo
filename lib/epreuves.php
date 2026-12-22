<?php
/**
 * lib/epreuves.php — épreuves par équipes d'Ianseo (équipes de finales, doubles mixtes).
 *
 * L'épreuve existe déjà dans Ianseo (Events, EvTeamEvent=1) avec ses règles
 * (EventClass : des groupes de catégories et un nombre d'archers par groupe,
 * ex. 3 hommes, ou 1 femme + 1 homme). Ianseo forme les équipes lui-même,
 * d'après deux champs de chaque archer :
 *   - la case « Épreuves par équipes » (EnTeamFEvent) ou « Équipes mixtes »
 *     (EnTeamMixEvent) selon l'épreuve ;
 *   - le numéro d'équipe (EnSubTeam) : UN SEUL par archer, partagé par toutes
 *     les épreuves.
 * Le module règle ces champs puis lance le calcul natif MakeTeamsAbs().
 *
 * Comme les champs sont partagés, une composition peut changer une autre
 * épreuve : Equipe_ev_compose() refait le découpage d'Ianseo, avant et après,
 * pour toutes les épreuves. Une épreuve dont les matchs sont établis n'est
 * jamais modifiée.
 */

/**
 * Épreuves par équipes de la compétition qui ont au moins une catégorie.
 *
 * @return array code => [code, name, mixed, field (case utilisée), partial, multi, limit, mode (club retenu), engaged,
 *                        need => groupe => nombre d'archers, labels => groupe => libellé, rules => [[groupe, div, cls, sous-classe, extra]]]
 */
function Equipe_events()
{
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    $tour = Equipe_tour_id();
    $rs = safe_r_SQL("SELECT e.EvCode, e.EvEventName, e.EvMixedTeam, e.EvPartialTeam, e.EvMultiTeam, e.EvMultiTeamNo, e.EvTeamCreationMode,
            EXISTS(SELECT 1 FROM Events s WHERE s.EvTournament=e.EvTournament AND s.EvCode=e.EvCode AND s.EvShootOff=1) AS ShootOff,
            EXISTS(SELECT 1 FROM TeamFinals WHERE TfTournament=e.EvTournament AND TfEvent=e.EvCode AND TfTeam<>0) AS Matches,
            EcTeamEvent, EcNumber, EcDivision, EcClass, EcSubClass, EcExtraAddons
        FROM Events e
        INNER JOIN EventClass ON EcTournament=e.EvTournament AND EcCode=e.EvCode AND EcTeamEvent<>0
        WHERE e.EvTournament=$tour AND e.EvTeamEvent=1
        ORDER BY e.EvProgr, e.EvCode, EcTeamEvent, EcDivision, EcClass");
    while ($r = safe_fetch($rs)) {
        $c = $r->EvCode;
        $g = intval($r->EcTeamEvent);
        if (!isset($out[$c])) {
            $out[$c] = [
                'code' => $c, 'name' => $r->EvEventName, 'mixed' => intval($r->EvMixedTeam) === 1,
                'field' => intval($r->EvMixedTeam) ? 'EnTeamMixEvent' : 'EnTeamFEvent',
                'partial' => (bool) intval($r->EvPartialTeam), 'multi' => (bool) intval($r->EvMultiTeam), 'limit' => intval($r->EvMultiTeamNo),
                'mode' => intval($r->EvTeamCreationMode),
                // EvShootOff : qualifiés validés (tir de barrage traité) ; TfTeam : tableau rempli.
                'engaged' => (bool) (intval($r->ShootOff) || intval($r->Matches)),
                'need' => [], 'labels' => [], 'rules' => [],
            ];
        }
        $out[$c]['need'][$g] = $out[$c]['need'][$g] ?? intval($r->EcNumber);
        $out[$c]['rules'][] = [$g, $r->EcDivision, $r->EcClass, $r->EcSubClass, intval($r->EcExtraAddons)];
    }
    $classes = Equipe_classes();
    foreach ($out as &$ev) {
        foreach (array_keys($ev['need']) as $g) {
            $sexes = [];
            foreach ($ev['rules'] as $r) if ($r[0] === $g) $sexes[$classes[$r[2]]['sex'] ?? -1] = true;
            $ev['labels'][$g] = count($sexes) === 1 ? ([0 => 'homme', 1 => 'femme'][array_key_first($sexes)] ?? 'archer') : 'archer';
        }
    }
    unset($ev);
    return $out;
}

/** Composition d'une équipe : « 3 hommes », « 1 femme + 1 homme ». */
function Equipe_ev_need_label(array $ev)
{
    $out = [];
    foreach ($ev['need'] as $g => $n) $out[] = $n . ' ' . $ev['labels'][$g] . ($n > 1 ? 's' : '');
    return implode(' + ', $out);
}

/** Champs des inscrits utilisés par les épreuves : EnId => [div, cls, sub-class, clubs, cases, numéro, extra]. */
function Equipe_ev_fields()
{
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    $rs = safe_r_SQL("SELECT EnId, EnDivision, EnClass, EnSubClass, EnCountry, EnCountry2, EnCountry3, EnTeamFEvent, EnTeamMixEvent, EnSubTeam,
            IFNULL(EdExtra,0) AS Extra
        FROM Entries LEFT JOIN ExtraData ON EdId=EnId AND EdType='P'
        WHERE EnTournament=" . Equipe_tour_id() . " AND EnAthlete=1 AND EnStatus<=1 ORDER BY EnId");
    while ($r = safe_fetch($rs)) {
        $out[intval($r->EnId)] = [
            'div' => $r->EnDivision, 'cls' => $r->EnClass, 'subcls' => (string) $r->EnSubClass, 'extra' => intval($r->Extra),
            'c1' => intval($r->EnCountry), 'c2' => intval($r->EnCountry2), 'c3' => intval($r->EnCountry3),
            'EnTeamFEvent' => intval($r->EnTeamFEvent), 'EnTeamMixEvent' => intval($r->EnTeamMixEvent), 'EnSubTeam' => intval($r->EnSubTeam),
        ];
    }
    return $out;
}

/** Club d'un archer pour une épreuve (EvTeamCreationMode, comme ifSqlForCountry()). */
function Equipe_ev_club(array $f, $mode)
{
    if ($mode === 1) return $f['c1'];
    if ($mode === 2) return $f['c2'];
    if ($mode === 3) return $f['c3'];
    return $f['c2'] ?: $f['c1'];
}

/** Archers qu'Ianseo peut prendre dans l'épreuve (case non regardée) : EnId => [groupe, club]. */
function Equipe_ev_eligible(array $ev, array $fields)
{
    $out = [];
    foreach ($fields as $id => $f) {
        $club = Equipe_ev_club($f, $ev['mode']);
        if (!$club) continue;
        foreach ($ev['rules'] as [$g, $div, $cls, $sub, $extra]) {
            if ($f['div'] !== $div || $f['cls'] !== $cls || ((string) $sub !== '' && $f['subcls'] !== $sub) || ($extra && !($f['extra'] & $extra))) continue;
            $out[$id] = ['g' => $g, 'club' => $club];
            break;
        }
    }
    return $out;
}

/** Il manque quelqu'un dans l'équipe ? (texte, '' si elle est complète). Équipe partielle autorisée : 2 archers suffisent. */
function Equipe_ev_missing(array $ev, array $members, array $eligible)
{
    $n = array_fill_keys(array_keys($ev['need']), 0);
    foreach ($members as $id) $n[$eligible[$id]['g']]++;
    if ($ev['partial'] && count($members) >= 2) return '';
    $miss = [];
    foreach ($ev['need'] as $g => $need) if ($n[$g] < $need) $miss[] = ($need - $n[$g]) . ' ' . $ev['labels'][$g] . ($need - $n[$g] > 1 ? 's' : '');
    return implode(' et ', $miss);
}

/**
 * Équipes qu'Ianseo formera pour l'épreuve avec ces valeurs de champs, en deux
 * temps comme lui :
 *   1. MakeTeamEligibles() : les équipes possibles, par club et par numéro ;
 *      avec EvMultiTeam, un groupe trop nombreux donne plusieurs équipes ;
 *   2. Obj_Rank_AbsTeam_calc : chaque équipe prend les meilleurs scores de
 *      chaque groupe. Un archer sans numéro (0) peut entrer dans n'importe
 *      quelle équipe de son club.
 * Les archers en trop restent remplaçants de l'équipe qui porte leur numéro.
 * Vérifié par dev/verifier-epreuves.php.
 *
 * @return array [[club, sub, members => [EnId…]], …]
 */
function Equipe_ev_compose(array $ev, array $fields, array $entries)
{
    $eligible = Equipe_ev_eligible($ev, $fields);
    $clubs = [];
    foreach ($eligible as $id => $x) {
        if ($fields[$id][$ev['field']] === 1) $clubs[$x['club']][$fields[$id]['EnSubTeam']][] = $id;
    }
    $out = [];
    foreach ($clubs as $club => $subs) {
        // 1. Équipes possibles
        $nums = [];
        foreach ($subs as $sub => $ids) {
            if (($ev['partial'] && count($ids) < 2) || Equipe_ev_missing($ev, $ids, $eligible) !== '') { unset($subs[$sub]); continue; }
            if (!$ev['multi']) { $nums[$sub] = true; continue; }
            $have = array_count_values(array_map(function ($id) use ($eligible) { return $eligible[$id]['g']; }, $ids));
            for ($k = $sub > 0 ? $sub : 1; array_sum($have) > 1 && (!$ev['limit'] || $k <= $ev['limit']); $k++) {
                $full = true;
                $n = 0;
                foreach ($have as $g => $v) {
                    $full = $full && $ev['need'][$g] <= $v;
                    $n += min($ev['need'][$g], $v);
                    $have[$g] = max(0, $v - $ev['need'][$g]);
                }
                if ($ev['partial'] ? $n > 1 : $full) $nums[$k] = true;
            }
        }
        ksort($nums);
        // 2. Remplissage par les meilleurs scores
        $all = $subs ? array_merge(...array_values($subs)) : [];
        Equipe_sort_by_score($all, $entries);
        $used = [];
        $teams = [];
        foreach (array_keys($nums) as $k) {
            $left = $ev['need'];
            $take = [];
            foreach ($all as $id) {
                $sub = $fields[$id]['EnSubTeam'];
                if (isset($used[$id]) || ($sub !== 0 && $sub !== $k) || $left[$eligible[$id]['g']] <= 0) continue;
                $left[$eligible[$id]['g']]--;
                $used[$id] = true;
                $take[] = $id;
            }
            if ($take && ($ev['partial'] || Equipe_ev_missing($ev, $take, $eligible) === '')) $teams[$k] = $take;
        }
        foreach ($all as $id) if (!isset($used[$id]) && isset($teams[$fields[$id]['EnSubTeam']])) $teams[$fields[$id]['EnSubTeam']][] = $id;
        foreach ($teams as $k => $m) $out[] = ['club' => $club, 'sub' => $k, 'members' => $m];
    }
    return $out;
}

/** Signature d'une composition, pour comparer avant et après. */
function Equipe_ev_signature(array $teams, $withSub = true)
{
    $s = [];
    foreach ($teams as $t) {
        $m = $t['members'];
        sort($m);
        $s[] = $t['club'] . ($withSub ? '#' . $t['sub'] : '') . ':' . implode(',', $m);
    }
    sort($s);
    return $s;
}

/** Score d'une équipe d'épreuve : les meilleurs de chaque groupe. null si elle n'est pas complète avec des scores. */
function Equipe_ev_score(array $ev, array $members, array $eligible, array $entries)
{
    $ids = array_values(array_filter($members, function ($id) use ($entries) { return $entries[$id]['score'] > 0 || $entries[$id]['hits'] > 0; }));
    Equipe_sort_by_score($ids, $entries);
    $left = $ev['need'];
    $best = [];
    foreach ($ids as $id) if ($left[$eligible[$id]['g']] > 0) { $best[] = $id; $left[$eligible[$id]['g']]--; }
    if (!$best || (!$ev['partial'] && array_sum($left) > 0)) return null;
    $sum = function ($k) use ($best, $entries) { return array_sum(array_map(function ($id) use ($entries, $k) { return $entries[$id][$k]; }, $best)); };
    return ['score' => $sum('score'), 'gold' => $sum('gold'), 'xnine' => $sum('xnine'), 'members' => $best];
}

/** Équipes natives de l'épreuve : « club#numéro » => score. */
function Equipe_ev_native($code)
{
    $out = [];
    $rs = safe_r_SQL("SELECT TeCoId, TeSubTeam, TeScore FROM Teams WHERE TeTournament=" . Equipe_tour_id() . " AND TeFinEvent=1 AND TeIsValidTeam=1 AND TeEvent=" . StrSafe_DB($code));
    while ($r = safe_fetch($rs)) $out[intval($r->TeCoId) . '#' . max(1, intval($r->TeSubTeam))] = intval($r->TeScore);
    return $out;
}

/** Nom d'équipe comme Ianseo : « Club », « Club (2) ». */
function Equipe_ev_team_name($club, $sub)
{
    return (Equipe_countries()[$club]['name'] ?? '?') . ($sub > 1 ? " ($sub)" : '');
}

/** Section unique de l'assistant pour une épreuve : archers par club (inscriptions en double et non classés exclus). */
function Equipe_ev_section(array $ev, array $entries)
{
    $clubs = [];
    foreach (Equipe_ev_eligible($ev, Equipe_ev_fields()) as $id => $x) if ($entries[$id]['counted']) $clubs[$x['club']][] = $id;
    return ['key' => $ev['code'], 'label' => $ev['name'], 'clubs' => $clubs];
}

/** Composition actuelle de l'épreuve, sans les archers que l'assistant ne liste pas. */
function Equipe_ev_current(array $ev, array $entries)
{
    $teams = [];
    foreach (Equipe_ev_compose($ev, Equipe_ev_fields(), $entries) as $t) {
        $m = array_values(array_filter($t['members'], function ($id) use ($entries) { return $entries[$id]['counted']; }));
        if ($m) $teams[] = ['sec' => $ev['code'], 'club' => $t['club'], 'members' => $m];
    }
    return $teams;
}

/**
 * Proposition : par club, les meilleurs scores (ou l'ordre d'inscription avant
 * le tir) de chaque groupe. Une équipe par club, plusieurs si l'épreuve
 * l'autorise (EvMultiTeam). Épreuve à un seul groupe : un remplaçant par équipe.
 */
function Equipe_ev_propose(array $ev, array $entries)
{
    $eligible = Equipe_ev_eligible($ev, Equipe_ev_fields());
    $byScore = Equipe_state()['started'];
    $max = $ev['multi'] ? ($ev['limit'] ?: PHP_INT_MAX) : 1;
    $teams = [];
    foreach (Equipe_ev_section($ev, $entries)['clubs'] as $club => $ids) {
        if ($byScore) Equipe_sort_by_score($ids, $entries);
        $mine = [];
        while (count($mine) < $max) {
            $left = $ev['need'];
            $take = [];
            foreach (Equipe_once($ids, $entries) as $id) if ($left[$eligible[$id]['g']] > 0) { $take[] = $id; $left[$eligible[$id]['g']]--; }
            if (!$take || Equipe_ev_missing($ev, $take, $eligible) !== '') break;
            $mine[] = $take;
            $ids = array_values(array_diff($ids, $take));
        }
        if (count($ev['need']) === 1 && !$ev['mixed']) {
            // Remplaçant : le premier archer restant qui n'est pas déjà dans l'équipe.
            foreach ($mine as &$m) foreach ($ids as $k => $id) {
                if (count(Equipe_once(array_merge($m, [$id]), $entries)) === count($m)) continue;
                $m[] = $id;
                unset($ids[$k]);
                break;
            }
        }
        unset($m);
        foreach ($mine as $m) $teams[] = ['sec' => $ev['code'], 'club' => $club, 'members' => $m];
    }
    return $teams;
}

/**
 * Numéro de chaque équipe d'un club : celui que tous ses archers ont déjà s'il
 * est libre (moins de changements, et les autres épreuves restent en place),
 * sinon le plus petit numéro libre. 0 (« sans numéro ») n'est gardé que pour
 * une équipe seule.
 */
function Equipe_ev_numbers(array $ev, array $teams, array $fields)
{
    $nums = [];
    foreach ($teams as $i => $m) {
        $have = array_unique(array_map(function ($id) use ($fields) { return $fields[$id]['EnSubTeam']; }, $m));
        $n = count($have) === 1 ? reset($have) : -1;
        if (($n > 0 || ($n === 0 && count($teams) === 1 && (!$ev['multi'] || count($m) <= array_sum($ev['need'])))) && !in_array($n, $nums, true) && (!$ev['multi'] || !$ev['limit'] || $n <= $ev['limit'])) $nums[$i] = $n;
    }
    foreach (array_keys($teams) as $i) {
        if (isset($nums[$i])) continue;
        for ($n = 1; in_array($n, $nums, true); $n++);
        $nums[$i] = $n;
    }
    return $nums;
}

/**
 * Épreuves dont les équipes changent entre deux états des champs.
 *
 * @return array code => [clubs concernés (noms)]
 */
function Equipe_ev_impact(array $before, array $after, array $entries)
{
    $out = [];
    foreach (Equipe_events() as $code => $ev) {
        $a = Equipe_ev_signature(Equipe_ev_compose($ev, $before, $entries));
        $b = Equipe_ev_signature(Equipe_ev_compose($ev, $after, $entries));
        if ($a === $b) continue;
        $clubs = [];
        foreach (array_merge(array_diff($a, $b), array_diff($b, $a)) as $s) $clubs[intval($s)] = Equipe_countries()[intval($s)]['name'] ?? '?';
        $out[$code] = array_values($clubs);
    }
    return $out;
}

/**
 * Plan d'une composition d'épreuve, sans rien écrire (même forme que Equipe_plan()).
 *
 * @param array $teamsIn [[club, members => [EnId…]], …]
 */
function Equipe_ev_plan($code, $teamsIn)
{
    $entries = Equipe_entries();
    $state = Equipe_state();
    $countries = Equipe_countries();
    $alerts = [];
    $err = function ($m) use (&$alerts) { $alerts[] = ['error', $m]; };
    $out = ['ok' => false, 'mode' => 'epreuve', 'alerts' => [], 'sections' => [], 'changes' => [], 'replaced' => [], 'token' => '',
        'state' => $state['code'], 'teams' => [], 'events' => []];
    $ev = Equipe_events()[$code] ?? null;
    if (!$ev) { $out['alerts'][] = ['error', 'Épreuve par équipes introuvable.']; return $out; }
    if ($state['locked']) $err('Liste des participants verrouillée : lecture seule.');
    if ($ev['engaged']) $err('Les matchs de cette épreuve sont établis : ses équipes ne se changent plus ici, mais dans Ianseo (Finales par équipes).');

    $fields = Equipe_ev_fields();
    $eligible = Equipe_ev_eligible($ev, $fields);
    $byClub = [];
    $placed = [];
    foreach ((array) $teamsIn as $t) {
        $club = intval($t['club'] ?? 0);
        $members = [];
        foreach ((array) ($t['members'] ?? []) as $id) {
            $id = intval($id);
            if (!isset($entries[$id], $eligible[$id]) || !$entries[$id]['counted'] || $eligible[$id]['club'] !== $club) {
                $err((isset($entries[$id]) ? Equipe_person($entries[$id]) : "L'archer n° $id") . " ne peut pas être dans cette équipe (épreuve, club ou inscription en double).");
                continue;
            }
            if (isset($placed[$id])) { $err(Equipe_person($entries[$id]) . ' est placé deux fois.'); continue; }
            $placed[$id] = true;
            $members[] = $id;
        }
        foreach (array_diff($members, Equipe_once($members, $entries)) as $id) $err(Equipe_person($entries[$id]) . ' est deux fois dans la même équipe, avec deux armes.');
        if ($members) $byClub[$club][] = $members;
    }

    // Champs après application. Un club dont les équipes ne changent pas n'est pas touché.
    $after = $fields;
    $current = [];
    foreach (Equipe_ev_compose($ev, $fields, $entries) as $t) $current[$t['club']][] = $t;
    $clubsAll = [];
    foreach ($eligible as $id => $x) $clubsAll[$x['club']][] = $id;
    $rows = [];
    $expected = [];
    $native = Equipe_ev_native($code);
    foreach ($clubsAll as $club => $ids) {
        $teams = $byClub[$club] ?? [];
        $asked = array_map(function ($m) use ($club) { return ['club' => $club, 'members' => $m]; }, $teams);
        // Inchangé : mêmes équipes, et aucun autre archer coché qui pourrait y entrer au fil des scores.
        $on = array_values(array_filter($ids, function ($id) use ($fields, $ev) { return $fields[$id][$ev['field']] === 1; }));
        $union = $teams ? array_merge(...$teams) : [];
        $fixed = count($teams) < 2 || !array_filter($on, function ($id) use ($fields) { return $fields[$id]['EnSubTeam'] === 0; });
        $same = Equipe_ev_signature($asked, false) === Equipe_ev_signature($current[$club] ?? [], false)
            && (!$teams || (count($on) === count($union) && !array_diff($on, $union) && $fixed));
        if ($ev['multi'] && $ev['limit'] && count($teams) > $ev['limit']) {
            $err(($countries[$club]['name'] ?? '?') . ' : ' . count($teams) . " équipes, l'épreuve en accepte {$ev['limit']} par club.");
        }
        $nums = $same ? [] : Equipe_ev_numbers($ev, $teams, $fields);
        $numOf = [];
        foreach ($teams as $i => $m) {
            foreach ($m as $id) $numOf[$id] = $nums[$i] ?? 0;
            $sub = $nums[$i] ?? null;
            if ($same) foreach ($current[$club] as $t) if (Equipe_ev_signature([$t], false) === Equipe_ev_signature([['club' => $club, 'members' => $m]], false)) $sub = $t['sub'];
            $missing = Equipe_ev_missing($ev, $m, $eligible);
            $sc = $missing === '' ? Equipe_ev_score($ev, $m, $eligible, $entries) : null;
            if ($missing === '') $expected[] = ['club' => $club, 'sub' => $ev['multi'] ? max(1, $sub) : $sub, 'members' => $m];
            $rows[] = [
                'name' => Equipe_ev_team_name($club, $sub), 'members' => $m, 'retained' => $sc['members'] ?? [],
                'score' => $sc['score'] ?? null, 'gold' => $sc['gold'] ?? 0, 'xnine' => $sc['xnine'] ?? 0,
                'before' => $native[$club . '#' . max(1, $sub)] ?? null,
                'alerts' => $missing !== '' ? ["Il manque $missing : Ianseo ne formera pas cette équipe"] : [],
            ];
        }
        if ($same) continue;
        foreach ($ids as $id) {
            $after[$id][$ev['field']] = isset($numOf[$id]) ? 1 : 0;
            if (isset($numOf[$id])) $after[$id]['EnSubTeam'] = $numOf[$id];
        }
    }

    // Contrôle : Ianseo formera bien les équipes demandées, ni plus ni moins.
    $real = Equipe_ev_compose($ev, $after, $entries);
    $diff = array_merge(array_diff(Equipe_ev_signature($real), Equipe_ev_signature($expected)), array_diff(Equipe_ev_signature($expected), Equipe_ev_signature($real)));
    if ($diff) {
        $names = [];
        foreach ($diff as $s) $names[intval($s)] = $countries[intval($s)]['name'] ?? '?';
        $err('Ianseo ne formerait pas les équipes demandées pour ' . implode(', ', $names)
            . ' : trop d\'archers dans une équipe (composition attendue : ' . Equipe_ev_need_label($ev) . ', et un remplaçant au plus).');
    }

    // Les champs sont partagés : effet sur les autres épreuves.
    $impact = Equipe_ev_impact($fields, $after, $entries);
    foreach ($impact as $c => $clubs) {
        if ($c === $code) continue;
        $o = Equipe_events()[$c];
        $txt = "{$o['name']} ($c)" . ' : ' . implode(', ', $clubs);
        if ($o['engaged']) $err("Cette composition changerait une épreuve dont les matchs sont établis — $txt. Ianseo n'a qu'un numéro d'équipe et une case par archer pour toutes les épreuves.");
        else $alerts[] = ['warn', "Une autre épreuve change aussi — $txt. Ianseo n'a qu'un numéro d'équipe et une case par archer : vérifiez-la ensuite."];
    }

    $changes = [];
    foreach ($after as $id => $f) {
        $c = [];
        foreach ([$ev['field'], 'EnSubTeam'] as $k) if ($f[$k] !== $fields[$id][$k]) $c[$k] = [$fields[$id][$k], $f[$k]];
        if (!$c) continue;
        $e = $entries[$id];
        $changes[] = ['id' => $id, 'name' => Equipe_person($e), 'club' => $countries[$eligible[$id]['club']]['name'] ?? '', 'cat' => Equipe_cat($e),
            'set' => $c, 'old' => $fields[$id][$ev['field']], 'new' => $f[$ev['field']], 'oldSub' => $fields[$id]['EnSubTeam'], 'newSub' => $f['EnSubTeam'],
            'why' => $e['dup'] ? 'inscrit plusieurs fois avec cette arme : seul le premier départ compte' : ''];
    }

    $names = function ($ids) use ($entries) { return array_map(function ($id) use ($entries) { return Equipe_person($entries[$id]) . ' (' . $entries[$id]['cls'] . ')'; }, $ids); };
    $rows = Equipe_rank($rows);
    foreach ($rows as &$r) { $r['members'] = $names($r['members']); $r['retained'] = $names($r['retained']); }
    unset($r);
    $gone = [];
    foreach ($current as $club => $ts) if (empty($byClub[$club])) $gone[] = $countries[$club]['name'] ?? '?';

    $out['alerts'] = $alerts;
    $out['ok'] = !array_filter($alerts, function ($a) { return $a[0] === 'error'; });
    $out['sections'][] = ['label' => $ev['name'] . " ($code)", 'sub' => Equipe_ev_need_label($ev), 'teams' => $rows, 'gone' => $gone];
    $out['changes'] = $changes;
    $out['events'] = array_values(array_unique(array_merge([$code], array_keys($impact))));
    $out['token'] = sha1(json_encode(['epreuve', $code, array_map(function ($c) { return [$c['id'], $c['set']]; }, $changes), $byClub]));
    return $out;
}

/**
 * Écrit les champs des archers (transaction, relecture) puis lance le calcul
 * natif MakeTeamsAbs() pour les seules épreuves qui changent.
 *
 * @param array $rows   EnId => [champ => valeur]
 * @param array $events codes des épreuves à recalculer
 * @return string '' ou le message d'erreur
 */
function Equipe_ev_write(array $rows, array $events)
{
    // Anciennes versions d'IANSEO : MakeTeamsAbs(club, division, classe), sans code d'épreuve. Rien ne serait recalculé.
    require_once 'Qualification/Fun_Qualification.local.inc.php';
    $params = (new ReflectionFunction('MakeTeamsAbs'))->getParameters();
    if (!$params || strcasecmp($params[0]->getName(), 'Societa') === 0) {
        return "Cette version d'IANSEO est trop ancienne pour composer une épreuve par équipes : mettez IANSEO à jour. Rien n'a été modifié.";
    }
    $error = Equipe_write_entries($rows);
    if ($error !== '') return $error;
    foreach ($events as $code) if (isset(Equipe_events()[$code])) MakeTeamsAbs(null, null, $code);
    return '';
}

/** Applique une composition d'épreuve. */
function Equipe_ev_apply($code, $teamsIn, $token, $confirm)
{
    $plan = Equipe_ev_plan($code, $teamsIn);
    if (!$plan['ok']) return ['ok' => false, 'msg' => 'La composition contient des erreurs : relancez l\'aperçu.', 'plan' => $plan];
    if (!hash_equals($plan['token'], (string) $token)) return ['ok' => false, 'msg' => 'Les inscriptions ont changé depuis l\'aperçu : relancez-le.', 'plan' => $plan];
    if ($plan['state'] === 'STARTED' && !$confirm) return ['ok' => false, 'msg' => 'Le tir a commencé : cochez « Je confirme ».'];
    $rows = [];
    $undo = [];
    foreach ($plan['changes'] as $c) {
        $rows[$c['id']] = array_map(function ($v) { return $v[1]; }, $c['set']);
        $undo[$c['id']] = ['set' => $c['set'], 'name' => $c['name']];
    }
    if ($rows) setModuleParameter(EQUIPE_MODULE, 'Undo', ['mode' => 'epreuve', 'event' => $code, 'at' => date('Y-m-d H:i:s'), 'user' => Equipe_user(), 'rows' => $undo]);
    $error = Equipe_ev_write($rows, $plan['events']);
    if ($error !== '') {
        setModuleParameter(EQUIPE_MODULE, 'Undo', '');
        return ['ok' => false, 'msg' => $error];
    }
    $summary = [];
    foreach ($plan['sections'][0]['teams'] as $t) $summary[] = $t['name'] . ' : ' . implode(', ', $t['members']);
    Equipe_log("Épreuve $code", count($rows) . ' archer(s) modifié(s)' . ($plan['state'] === 'STARTED' ? ' — tir commencé, confirmé' : '')
        . ($summary ? ' — ' . implode(' | ', $summary) : ''));
    return ['ok' => true, 'msg' => (count($rows) ? count($rows) . ' archer(s) modifié(s)' : 'Rien à changer') . ", équipes de l'épreuve $code recalculées par Ianseo."];
}

/** Annule la dernière application d'épreuve ($u : paramètre « Undo »). */
function Equipe_ev_undo(array $u)
{
    $fields = Equipe_ev_fields();
    $after = $fields;
    $rows = [];
    $skipped = [];
    foreach ($u['rows'] as $id => $r) {
        $id = intval($id);
        if (!isset($fields[$id])) continue;
        $changed = false;
        foreach ($r['set'] as $k => $v) if (($fields[$id][$k] ?? null) !== intval($v[1])) $changed = true;
        if ($changed) { $skipped[] = $r['name']; continue; }
        foreach ($r['set'] as $k => $v) $rows[$id][$k] = $after[$id][$k] = intval($v[0]);
    }
    $impact = Equipe_ev_impact($fields, $after, Equipe_entries());
    foreach (array_keys($impact) as $c) {
        if (Equipe_events()[$c]['engaged']) return ['ok' => false, 'msg' => "Annulation impossible : les matchs de l'épreuve $c sont établis."];
    }
    $error = Equipe_ev_write($rows, array_values(array_unique(array_merge([(string) $u['event']], array_keys($impact)))));
    if ($error !== '') return ['ok' => false, 'msg' => $error];
    setModuleParameter(EQUIPE_MODULE, 'Undo', '');
    $skip = $skipped ? ' Modifiés depuis, laissés tels quels : ' . implode(', ', $skipped) . '.' : '';
    Equipe_log('Annulation', "Épreuve {$u['event']} : " . count($rows) . ' archer(s) remis comme avant le ' . $u['at'] . '.' . $skip);
    return ['ok' => true, 'msg' => count($rows) . ' archer(s) remis comme avant.' . $skip];
}
