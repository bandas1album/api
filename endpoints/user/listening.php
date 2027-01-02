<?php

/** Folga para o atraso da rede entre um envio e outro. */
const API_LISTENING_SLACK = 15;
/** No primeiro envio não há um anterior para comparar. */
const API_LISTENING_FIRST = 300;
const API_LISTENING_MAX_ITEMS = 50;

/**
 * Soma o tempo que a pessoa ouviu desde o último envio.
 *
 * `items`: [{ album (slug), track (posição, ou -1), seconds, length? }]. O tempo
 * somado nunca passa do que correu no relógio, então as horas não dá para inflar.
 */
function api_user_listening($request) {
  global $wpdb;

  $user_id = get_current_user_id();
  $plays = [];
  foreach (array_slice((array) $request['items'], 0, API_LISTENING_MAX_ITEMS) as $item) {
    $slug = is_array($item) ? sanitize_title((string) ($item['album'] ?? '')) : '';
    $seconds = is_array($item) ? (float) ($item['seconds'] ?? 0) : 0;
    if ($slug === '' || !is_finite($seconds) || $seconds <= 0) {
      continue;
    }
    $plays[] = [
      'slug' => $slug,
      'track' => (int) ($item['track'] ?? API_WHOLE_ALBUM),
      'seconds' => $seconds,
      'length' => (float) ($item['length'] ?? 0),
    ];
  }

  $now = time();
  $last = (int) get_user_meta($user_id, 'listening_at', true);
  $allowed = $last ? max(0, $now - $last) + API_LISTENING_SLACK : API_LISTENING_FIRST;
  $sent = array_sum(array_column($plays, 'seconds'));
  $scale = $sent > $allowed ? $allowed / $sent : 1;
  update_user_meta($user_id, 'listening_at', $now);

  $albums = [];
  $before = [];
  foreach ($plays as $play) {
    $slug = $play['slug'];
    if (!array_key_exists($slug, $albums)) {
      $post = api_comment_album($slug);
      $albums[$slug] = $post ? [
        'id' => $post->ID,
        'tracks' => api_normalize_album_tracklist(get_post_meta($post->ID, 'tracklist', true)),
        'whole' => false,
      ] : null;
      $before[$slug] = $post ? count(api_album_heard_tracks($user_id, $post->ID)) : 0;
    }
    $album = $albums[$slug];
    $seconds = (int) round($play['seconds'] * $scale);
    if (!$album || $seconds <= 0) {
      continue;
    }

    $track = isset($album['tracks'][$play['track']]) ? $play['track'] : API_WHOLE_ALBUM;
    $length = $track >= 0 ? api_duration_seconds($album['tracks'][$track]['duration']) : 0;
    if (!$length) {
      $length = min(4 * HOUR_IN_SECONDS, max(0, $play['length']));
    }
    // Sem a duração do vídeo inteiro não há como saber se o álbum foi ouvido.
    $needed = $track >= 0
      ? api_heard_threshold($length)
      : ($length ? (int) ceil($length * API_ALBUM_HEARD_RATIO) : PHP_INT_MAX);

    $key = ['user_id' => $user_id, 'album_id' => $album['id'], 'track' => $track];
    $was_heard = $track < 0 && (int) $wpdb->get_var($wpdb->prepare(
      'SELECT heard FROM ' . api_listening_table() . ' WHERE user_id = %d AND album_id = %d AND track = %d',
      $key['user_id'], $key['album_id'], $key['track']
    ));
    $wpdb->query($wpdb->prepare(
      'INSERT INTO ' . api_listening_table() . ' (user_id, album_id, track, seconds, heard, updated_at)
       VALUES (%1$d, %2$d, %3$d, %4$d, %4$d >= %5$d, \'%6$s\')
       ON DUPLICATE KEY UPDATE
         heard = heard OR seconds + %4$d >= %5$d,
         seconds = seconds + %4$d,
         updated_at = \'%6$s\'',
      $user_id, $album['id'], $track, $seconds, $needed, current_time('mysql', true)
    ));
    if ($track < 0 && !$was_heard) {
      $albums[$slug]['whole'] = (bool) (int) $wpdb->get_var($wpdb->prepare(
        'SELECT heard FROM ' . api_listening_table() . ' WHERE user_id = %d AND album_id = %d AND track = %d',
        $key['user_id'], $key['album_id'], $key['track']
      ));
    }
  }

  $result = [];
  foreach (array_filter($albums) as $slug => $album) {
    $heard = api_album_heard_tracks($user_id, $album['id']);
    $enough = (int) ceil(count($album['tracks']) * API_ALBUM_HEARD_RATIO);
    // Só na hora em que completa: quem desmarcar depois não é contrariado.
    $completed = $album['whole'] || ($enough && $before[$slug] < $enough && count($heard) >= $enough);
    if ($completed) {
      api_user_mark_listened($user_id, $album['id']);
    }
    $result[] = ['slug' => $slug, 'heard' => $heard, 'completed' => $completed];
  }

  return rest_ensure_response(['albums' => $result]);
}

/** Marca como ouvido, sem desmarcar o que já estava. */
function api_user_mark_listened($user_id, $album_id) {
  $listened = get_user_meta($user_id, 'listened_albums', true);
  $listened = is_array($listened) ? array_map('absint', $listened) : [];
  if (!in_array($album_id, $listened, true)) {
    user_toggle_album($user_id, $album_id, 'listened');
  }
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/user/listening', [
    'methods' => WP_REST_Server::CREATABLE,
    'callback' => 'api_user_listening',
    'permission_callback' => 'api_permission_logged_in',
    'args' => [
      'items' => ['required' => true, 'type' => 'array'],
    ],
  ]);
});
