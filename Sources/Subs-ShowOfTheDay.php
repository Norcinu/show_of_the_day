<?php
if (!defined('SMF'))
    die('No direct access...');

/**
 * Callback executed by SMF's Scheduled Tasks runner.
 */
function scheduled_show_of_the_day()
{
    global $sourcedir, $modSettings, $user_info;

    $board_id    = !empty($modSettings['sotd_board_id']) ? (int) $modSettings['sotd_board_id'] : 1;
    $member_id   = !empty($modSettings['sotd_member_id']) ? (int) $modSettings['sotd_member_id'] : 1;
    $poster_name = 'ShowBot';

    $today = date('m-d');
    $show  = sotd_fetch_relisten_show($today);

    if (empty($show))
    {
        log_error('Show of the Day: No show returned from Relisten API for' . 
            $today . 
            ' (check API reachability, configured artists, or recent history).', 'general', __FILE__, __LINE__);

        return true;
    }

    if (!empty($modSettings['sotd_last_id']) && $modSettings['sotd_last_id'] === $show['id'])
    {
        log_error('Show of the Day: Skipped posting duplicate show ' . $show['id'] . '.', 'general', __FILE__, __LINE__);
        return true;
    }

    $topic_id = !empty($modSettings['sotd_topic_id']) ? (int) $modSettings['sotd_topic_id'] : 0;
    if ($topic_id > 0 && !sotd_topic_exists($topic_id))
        $topic_id = 0;

    $show_title = $show['band'] . ' — ' . $show['date'] . ' — ' . $show['venue'];
    $subject    = ($topic_id === 0)
        ? 'Show of the Day'
        : 'Re: Show of the Day';

    $header_note = !empty($show['is_fallback'])
        ? '[i]No show on ' . $today . ' — picking a top-rated show from this week (' . $show['fallback_mm_dd'] . ').[/i]' . "\n\n"
        : '';

    $body = $header_note
          . '[b]' . $show_title . '[/b]' . "\n"
          . '[i]Source: ' . $show['source'] . '[/i]' . "\n\n"
          . '[b]Setlist:[/b]' . "\n" . $show['setlist'] . "\n\n"
          . '[url=' . $show['url'] . ']Listen on Relisten[/url]';

    if (empty($user_info) || !is_array($user_info))
    {
        $user_info = array(
            'id' => $member_id,
            'ip' => '127.0.0.1',
            'ip2' => '127.0.0.1',
            'name' => $poster_name,
            'is_guest' => false,
            'is_admin' => false,
            'is_mod' => false,
            'permissions' => array(),
            'groups' => array(0),
        );
    }

    $msgOptions = array(
        'id' => 0,
        'subject' => $subject,
        'body' => $body,
        'smileys_enabled' => true,
        'modify_reason' => '',
    );

    $topicOptions = array(
        'id' => $topic_id,
        'board' => $board_id,
        'lock_mode' => null,
        'sticky_mode' => ($topic_id === 0) ? 1 : null,
        'mark_as_read' => false,
    );

    $posterOptions = array(
        'id' => $member_id,
        'name' => $poster_name,
        'email' => '',
        'ip' => '127.0.0.1',
        'update_post_count' => true,
    );

    require_once($sourcedir . '/Subs-Post.php');
    createPost($msgOptions, $topicOptions, $posterOptions);

    if ($topic_id === 0 && !empty($topicOptions['id']))
        updateSettings(array('sotd_topic_id' => (int) $topicOptions['id']));

    sotd_record_posted_id($show['id']);

    return true;
}

/**
 * Checks whether a given topic ID still exists in SMF's topics table.
 */
function sotd_topic_exists($topic_id)
{
    global $smcFunc;

    $request = $smcFunc['db_query']('', '
        SELECT id_topic
        FROM {db_prefix}topics
        WHERE id_topic = {int:topic_id}
        LIMIT 1',
        array(
            'topic_id' => (int) $topic_id,
        )
    );

    $exists = $smcFunc['db_num_rows']($request) > 0;
    $smcFunc['db_free_result']($request);

    return $exists;
}

/**
 * Parses $modSettings['sotd_artists'] (one "slug|Band Name" per line)
 * into an associative array of slug => Band Name.
 */
function sotd_get_artists()
{
    global $modSettings;

    $raw = !empty($modSettings['sotd_artists'])
        ? $modSettings['sotd_artists']
        : "grateful-dead|Grateful Dead\nphish|Phish\nmoe|moe.\nwidespread-panic|Widespread Panic";

    $artists = array();
    $lines   = preg_split('/\r\n|\r|\n/', $raw);

    foreach ($lines as $line)
    {
        $line = trim($line);
        if ($line === '' || strpos($line, '|') === false)
            continue;

        list($slug, $name) = explode('|', $line, 2);
        $slug = trim($slug);
        $name = trim($name);

        if ($slug !== '' && $name !== '')
            $artists[$slug] = $name;
    }

    return $artists;
}

/**
 * Fetches today's best show across configured artists via Relisten API.
 * If no band played on the exact date, expands outward day-by-day
 * across the same week (up to +/- 3 days).
 *
 * @param string $mm_dd Date in 'm-d' format (e.g. '12-26')
 * @return array|null Normalised show array, or null if no show found
 */
function sotd_fetch_relisten_show($mm_dd)
{
    global $sourcedir;
    require_once($sourcedir . '/Subs-Package.php');

    $artists = sotd_get_artists();
    if (empty($artists))
        return null;

    // Leap-year anchor keeps 02-29 valid across non-leap years
    $base_ts = strtotime('2024-' . $mm_dd);
    if ($base_ts === false)
        return null;

    $offsets     = array(0, -1, 1, -2, 2, -3, 3);
    $exclude_ids = sotd_get_recent_ids();

    foreach ($offsets as $offset)
    {
        $check_mm_dd = date('m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days', $base_ts));
        $candidates  = array();

        foreach ($artists as $slug => $band_name)
        {
            $show = sotd_fetch_artist_best_on_date($slug, $band_name, $check_mm_dd, $exclude_ids);
            if (!empty($show))
                $candidates[] = $show;
        }

        $winner = sotd_pick_winner($candidates);
        if (!empty($winner))
        {
            $winner['is_fallback']    = ($offset !== 0);
            $winner['fallback_mm_dd'] = $check_mm_dd;
            return $winner;
        }
    }

    return null;
}

/**
 * Queries Relisten's on-date endpoint for a single artist and picks the top-rated show.
 */
function sotd_fetch_artist_best_on_date($slug, $band_name, $mm_dd, $exclude_ids = array())
{
    list($month, $day) = explode('-', $mm_dd);
    $url = sprintf(
        'https://api.relisten.net/api/v2/artists/%s/shows/on-date?month=%d&day=%d',
        urlencode($slug),
        (int) $month,
        (int) $day
    );

    /* $raw = fetch_web_data($url);
    if (empty($raw))
        return null;

    $shows = json_decode($raw, true);
    if (!is_array($shows) || empty($shows))
        return null;
     */

    $raw = fetch_web_data($url);
    if (empty($raw))
    {
        log_error('Show of the Day: Empty response from Relisten API for ' . $slug . ' (' . $mm_dd . ').', 'general', __FILE__, __LINE__);
        return null;
    }

    $shows = json_decode($raw, true);
    if (!is_array($shows))
    {
        log_error('Show of the Day: Invalid JSON from Relisten API for ' . $slug . ' (' . $mm_dd . ').', 'general', __FILE__, __LINE__);
        return null;
    }

    if (empty($shows))
        return null; // Normal case: this band simply didn't play on this date

    $best_show  = null;
    $best_score = -1.0;

    foreach ($shows as $item)
    {
        if (empty($item['display_date']))
            continue;

        $candidate_id = $slug . '-' . $item['display_date'];
        if (in_array($candidate_id, $exclude_ids, true))
            continue;

        $rating       = isset($item['avg_rating']) ? (float) $item['avg_rating'] : 0.0;
        $review_count = isset($item['source_count']) ? (int) $item['source_count'] : 0;
        $score        = sotd_weighted_score($rating, $review_count);

        if ($score > $best_score)
        {
            $best_score = $score;
            $best_show  = $item;
        }
    }

    if (empty($best_show))
        return null;

    return sotd_fetch_relisten_show_details($slug, $band_name, $best_show);
}

/**
 * Picks the best available source from a Relisten show's sources array.
 * Priority: Soundboard (SBD) > Respected taper/transferrer > Weighted rating.
 */
function sotd_pick_best_source($sources)
{
    if (empty($sources) || !is_array($sources))
        return null;

    $preferred_names = array(
        'charlie miller',
        'miller',
        'betty cantor',
        'betty board',
        'hunter seamons',
        'barry glassberg',
        'rob eaton',
        'dan healy',
        'owsley',
        'bear',
        'scott clugston',
        'toby',
    );

    $best_source = null;
    $best_score  = -1.0;

    foreach ($sources as $src)
    {
        $score = 0.0;

        $meta = strtolower(
            (isset($src['source']) ? $src['source'] : '') . ' ' .
            (isset($src['lineage']) ? $src['lineage'] : '') . ' ' .
            (isset($src['taper']) ? $src['taper'] : '') . ' ' .
            (isset($src['transferrer']) ? $src['transferrer'] : '') . ' ' .
            (isset($src['description']) ? $src['description'] : '')
        );

        $is_sbd = !empty($src['is_soundboard'])
            || (strpos($meta, 'sbd') !== false)
            || (strpos($meta, 'soundboard') !== false);

        if ($is_sbd)
            $score += 1000.0;

        foreach ($preferred_names as $name)
        {
            if (strpos($meta, $name) !== false)
            {
                $score += 100.0;
                break;
            }
        }

        $rating  = isset($src['avg_rating']) ? (float) $src['avg_rating'] : 0.0;
        $reviews = isset($src['num_reviews']) ? (int) $src['num_reviews'] : 0;
        $score  += sotd_weighted_score($rating, $reviews);

        if ($score > $best_score)
        {
            $best_score  = $score;
            $best_source = $src;
        }
    }

    return $best_source;
}

/**
 * Hits the single-show endpoint to grab the best source, setlist, and venue details.
 */
function sotd_fetch_relisten_show_details($slug, $band_name, $summary)
{
    $date = $summary['display_date'];
    $detail_url = sprintf(
        'https://api.relisten.net/api/v2/artists/%s/shows/%s',
        urlencode($slug),
        urlencode($date)
    );

    $raw = fetch_web_data($detail_url);
    $detail = !empty($raw) ? json_decode($raw, true) : array();

    $venue = 'Unknown Venue';
    if (!empty($detail['venue']['name']))
    {
        $venue = $detail['venue']['name'];
        if (!empty($detail['venue']['location']))
            $venue .= ', ' . $detail['venue']['location'];
    }
    elseif (!empty($summary['venue']['name']))
    {
        $venue = $summary['venue']['name'];
    }

    $best_source = !empty($detail['sources']) ? sotd_pick_best_source($detail['sources']) : null;

    $setlist_lines = array();
    if (!empty($best_source['sets']))
    {
        foreach ($best_source['sets'] as $set)
        {
            $set_name = !empty($set['name']) ? $set['name'] : 'Set';
            $tracks = array();
            if (!empty($set['tracks']))
            {
                foreach ($set['tracks'] as $track)
                {
                    if (!empty($track['title']))
                        $tracks[] = $track['title'];
                }
            }
            if (!empty($tracks))
                $setlist_lines[] = '[b]' . $set_name . ':[/b] ' . implode(', ', $tracks);
        }
    }

    $source_label = 'Unknown source';
    if (!empty($best_source))
    {
        $parts = array();
        if (!empty($best_source['is_soundboard']))
            $parts[] = 'SBD';
        if (!empty($best_source['taper']))
            $parts[] = 'Taper: ' . $best_source['taper'];
        if (!empty($best_source['transferrer']))
            $parts[] = 'Transfer: ' . $best_source['transferrer'];

        $source_label = !empty($parts)
            ? implode(' | ', $parts)
            : (!empty($best_source['source']) ? $best_source['source'] : 'Archive Source');
    }

    $url_date = str_replace('-', '/', $date);

    return array(
        'id'           => $slug . '-' . $date,
        'band'         => $band_name,
        'date'         => $date,
        'venue'        => $venue,
        'source'       => $source_label,
        'setlist'      => !empty($setlist_lines) ? implode("\n", $setlist_lines) : 'Setlist unavailable.',
        'avg_rating'   => isset($summary['avg_rating']) ? (float) $summary['avg_rating'] : 0.0,
        'review_count' => isset($summary['source_count']) ? (int) $summary['source_count'] : 0,
        'url'          => 'https://relisten.net/' . $slug . '/' . $url_date,
    );
}

/**
 * Picks the highest-scoring show from any number of artist candidates.
 */
function sotd_pick_winner($candidates)
{
    if (empty($candidates))
        return null;

    $scored = array();
    foreach ($candidates as $show)
    {
        $scored[] = array(
            'show'  => $show,
            'score' => sotd_weighted_score($show['avg_rating'], $show['review_count']),
        );
    }

    usort($scored, function ($a, $b) {
        if (abs($a['score'] - $b['score']) < 0.05)
            return 0;
        return ($a['score'] > $b['score']) ? -1 : 1;
    });

    $top_score = $scored[0]['score'];
    $tied = array();
    foreach ($scored as $entry)
    {
        if (abs($entry['score'] - $top_score) < 0.05)
            $tied[] = $entry['show'];
    }

    return $tied[date('z') % count($tied)];
}

/**
 * Computes a Bayesian-style weighted score to balance rating and review/source count.
 */
function sotd_weighted_score($rating, $votes, $min_votes = 10, $baseline = 4.0)
{
    $rating = (float) $rating;
    $votes  = (int) $votes;

    if ($votes === 0 || $rating <= 0)
        return 0.0;

    return (($votes * $rating) + ($min_votes * $baseline)) / ($votes + $min_votes);
}

/**
 * Returns the list of recently posted show IDs from $modSettings.
 */
function sotd_get_recent_ids()
{
    global $modSettings;

    if (empty($modSettings['sotd_recent_ids']))
        return array();

    $ids = json_decode($modSettings['sotd_recent_ids'], true);
    return is_array($ids) ? $ids : array();
}

/**
 * Appends a show ID to the recent history list, capped at $max_items.
 */
function sotd_record_posted_id($show_id, $max_items = 60)
{
    $recent = sotd_get_recent_ids();

    $recent = array_values(array_diff($recent, array($show_id)));
    $recent[] = $show_id;

    if (count($recent) > $max_items)
        $recent = array_slice($recent, -$max_items);

    updateSettings(array(
        'sotd_last_id'    => $show_id,
        'sotd_recent_ids' => json_encode($recent),
    ));
}

/**
 * Hook: integrate_admin_areas
 * Adds "Show of the Day" as a sub-tab under Configuration -> Modification Settings.
 */
function sotd_admin_areas(&$admin_areas)
{
    $admin_areas['config']['areas']['modsettings']['subsections']['sotd'] = array('Show of the Day');
}

/**
 * Hook: integrate_modify_modifications
 * Maps ?action=admin;area=modsettings;sa=sotd to our settings handler.
 */
function sotd_modify_modifications(&$subActions)
{
    $subActions['sotd'] = 'sotd_settings_page';
}

/**
 * Renders and saves the Show of the Day settings page,
 * with a manual trigger button to run scheduled_show_of_the_day() immediately.
 */
function sotd_settings_page($return_config = false)
{
    global $context, $scripturl, $txt, $modSettings;

    $txt['sotd_board_id']  = 'Target Board ID';
    $txt['sotd_member_id'] = 'Bot Poster Member ID';
    $txt['sotd_topic_id']  = 'Stickied Topic ID (leave 0 to auto-create)';
    $txt['sotd_artists']   = 'Bands (Relisten slug|Display Name, one per line)';

    if (empty($modSettings['sotd_artists']))
        $modSettings['sotd_artists'] = "grateful-dead|Grateful Dead\nphish|Phish\nmoe|moe.\nwidespread-panic|Widespread Panic";

    $config_vars = array(
        array('int', 'sotd_board_id', 'postinput' => 'Numeric board ID where daily shows will be posted.'),
        array('int', 'sotd_member_id', 'postinput' => 'Numeric member ID of the account posting the shows.'),
        array('int', 'sotd_topic_id', 'postinput' => 'Auto-filled after the first post. Set to 0 to create a new stickied thread.'),
        array('large_text', 'sotd_artists', '6', 'postinput' => 'One per line using <code>slug|Display Name</code> (e.g. <code>goose|Goose</code>). Delete a line to remove a band.'),
    );

    if ($return_config)
        return $config_vars;

    $context['page_title']     = 'Show of the Day Settings';
    $context['post_url']       = $scripturl . '?action=admin;area=modsettings;save;sa=sotd';
    $context['settings_title'] = 'Show of the Day';

    if (isset($_GET['run_now']))
    {
        checkSession('get');
        scheduled_show_of_the_day();
        redirectexit('action=admin;area=modsettings;sa=sotd;ran=1');
    }

    if (isset($_GET['save']))
    {
        checkSession();
        saveDBSettings($config_vars);
        redirectexit('action=admin;area=modsettings;sa=sotd');
    }

    $run_url = $scripturl . '?action=admin;area=modsettings;sa=sotd;run_now=1;' . $context['session_var'] . '=' . $context['session_id'];
    $context['settings_message'] = '';

    if (isset($_GET['ran']))
        $context['settings_message'] .= '<div class="infobox">Show of the Day task executed. Check your target board (or error log if nothing posted).</div>';

    $context['settings_message'] .= '
        <div class="windowbg">
            <strong>Manual Test:</strong> Run the scheduled task right now using the current saved settings.<br><br>
            <a class="button" href="' . $run_url . '">Post Show Now</a>
        </div>';

    prepareDBSettingContext($config_vars);
}
