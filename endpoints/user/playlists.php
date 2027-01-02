<?php

/**
 * Playlists da conta: faixas de vários álbuns, na ordem da pessoa.
 *
 * Ficam no user meta `playlists`. Cada faixa guarda o vídeo e, quando ele traz o
 * álbum inteiro, o trecho (start/end, em segundos). Título e capa vêm do álbum
 * na hora da leitura, então acompanham as correções do cadastro.
 */

const API_PLAYLISTS_MAX = 50;
const API_PLAYLIST_TRACKS_MAX = 300;
const API_PLAYLIST_NAME_MAX = 60;

function api_get_user_playlists() {
  $playlists = get_user_meta(get_current_user_id(), 'playlists', true);
  return is_array($playlists) ? array_values($playlists) : [];
}

function api_save_user_playlists(array $playlists) {
  // update_user_meta remove barras invertidas.
  update_user_meta(get_current_user_id(), 'playlists', wp_slash(array_values($playlists)));
}

/** Formato da API: faixas com os dados do álbum; fora do ar não aparece. */
function api_playlists_response(array $playlists) {
  $ids = [];
  foreach ($playlists as $playlist) {
    $ids = array_merge($ids, array_column($playlist['tracks'], 'album'));
  }
  $ids = array_values(array_unique($ids));

  $albums = [];
  if ($ids) {
    $posts = get_posts([
      'post_type' => 'album',
      'post_status' => 'publish',
      'post__in' => $ids,
      'posts_per_page' => -1,
    ]);
    $covers = api_album_cover_urls(wp_list_pluck($posts, 'ID'), 'thumbnail');
    foreach ($posts as $post) {
      $links = json_decode((string) get_post_meta($post->ID, 'links', true), true);
      $albums[$post->ID] = [
        'slug' => $post->post_name,
        'title' => api_decode_text(get_the_title($post)),
        'artist' => api_decode_text(get_post_meta($post->ID, 'artist', true)),
        'cover' => $covers[$post->ID] ?? '',
        'links' => [
          'spotify' => is_array($links) ? (string) ($links['spotify'] ?? '') : '',
          'deezer' => is_array($links) ? (string) ($links['deezer'] ?? '') : '',
        ],
      ];
    }
  }

  return array_map(function ($playlist) use ($albums) {
    $tracks = [];
    foreach ($playlist['tracks'] as $track) {
      if (isset($albums[$track['album']])) {
        $tracks[] = ['album' => $albums[$track['album']]] + $track;
      }
    }
    return ['id' => $playlist['id'], 'name' => $playlist['name'], 'tracks' => $tracks];
  }, $playlists);
}

/** @return string|WP_Error */
function api_playlist_name($value) {
  $name = trim(sanitize_text_field((string) $value));
  if ($name === '') {
    return new WP_Error('error', api_text('Dê um nome à playlist.', 'Name the playlist.'), ['status' => 400]);
  }
  return mb_substr($name, 0, API_PLAYLIST_NAME_MAX);
}

/** @return array|WP_Error */
function api_playlist_track($value) {
  $value = is_array($value) ? $value : [];
  $youtube_id = (string) ($value['youtube_id'] ?? '');
  $album = get_page_by_path(sanitize_title($value['album'] ?? ''), OBJECT, 'album');

  if (!$album || $album->post_status !== 'publish' || !preg_match('/^[a-zA-Z0-9_-]{11}$/', $youtube_id)) {
    return new WP_Error('error', api_text('Esta faixa não pode ser adicionada.', 'This track cannot be added.'), ['status' => 400]);
  }

  // Com posição na lista de faixas, nome e duração são os do cadastro.
  $index = (int) ($value['index'] ?? -1);
  $listed = api_normalize_album_tracklist(get_post_meta($album->ID, 'tracklist', true))[$index] ?? null;
  $name = $listed ? $listed['name'] : sanitize_text_field((string) ($value['name'] ?? ''));
  $duration = $listed ? $listed['duration'] : (string) ($value['duration'] ?? '');
  $start = max(0, round((float) ($value['start'] ?? 0), 2));
  $end = round((float) ($value['end'] ?? 0), 2);

  return [
    'id' => bin2hex(random_bytes(6)),
    'album' => (int) $album->ID,
    'index' => $listed ? $index : -1,
    'name' => mb_substr($name !== '' ? $name : get_the_title($album), 0, 200),
    'duration' => preg_match('/^[\d:]{1,8}$/', $duration) ? $duration : '',
    'youtube_id' => $youtube_id,
    'start' => $start,
    'end' => $end > $start ? $end : 0,
  ];
}

function api_add_playlist_track(array &$playlist, array $track) {
  foreach ($playlist['tracks'] as $saved) {
    // O mesmo trecho do mesmo vídeo: já está na playlist.
    if ($saved['youtube_id'] === $track['youtube_id'] && abs($saved['start'] - $track['start']) < 1) {
      return true;
    }
  }
  if (count($playlist['tracks']) >= API_PLAYLIST_TRACKS_MAX) {
    return new WP_Error('error', api_text('Esta playlist está cheia.', 'This playlist is full.'), ['status' => 400]);
  }
  $playlist['tracks'][] = $track;
  return true;
}

function api_user_get_playlists() {
  return rest_ensure_response(['data' => api_playlists_response(api_get_user_playlists())]);
}

function api_user_create_playlist($request) {
  $name = api_playlist_name($request['name']);
  if (is_wp_error($name)) {
    return $name;
  }

  $playlists = api_get_user_playlists();
  if (count($playlists) >= API_PLAYLISTS_MAX) {
    return new WP_Error('error', api_text('Você chegou ao limite de playlists.', 'You have reached the playlist limit.'), ['status' => 400]);
  }

  $playlist = ['id' => bin2hex(random_bytes(6)), 'name' => $name, 'tracks' => []];
  if ($request['track']) {
    $track = api_playlist_track($request['track']);
    if (is_wp_error($track)) {
      return $track;
    }
    $playlist['tracks'][] = $track;
  }

  array_unshift($playlists, $playlist);
  api_save_user_playlists($playlists);
  return new WP_REST_Response(api_playlists_response([$playlist])[0], 201);
}

/**
 * Acha a playlist do pedido, aplica a mudança e devolve como ela ficou.
 *
 * @param callable $change Recebe a playlist por referência; pode devolver WP_Error.
 */
function api_change_playlist($request, callable $change) {
  $playlists = api_get_user_playlists();
  $position = array_search($request['id'], array_column($playlists, 'id'), true);
  if ($position === false) {
    return new WP_Error('error', api_text('Playlist não encontrada.', 'Playlist not found.'), ['status' => 404]);
  }

  $result = $change($playlists[$position]);
  if (is_wp_error($result)) {
    return $result;
  }
  api_save_user_playlists($playlists);
  return rest_ensure_response(api_playlists_response([$playlists[$position]])[0]);
}

/** Renomeia (`name`) e/ou reordena (`order`: ids das faixas). */
function api_user_update_playlist($request) {
  return api_change_playlist($request, function (&$playlist) use ($request) {
    if ($request['name'] !== null) {
      $name = api_playlist_name($request['name']);
      if (is_wp_error($name)) {
        return $name;
      }
      $playlist['name'] = $name;
    }
    if (is_array($request['order'])) {
      $order = array_flip(array_filter($request['order'], 'is_string'));
      // Quem não veio no pedido (álbum fora do ar) fica no fim; nada se perde.
      usort($playlist['tracks'], fn($a, $b) => ($order[$a['id']] ?? PHP_INT_MAX) <=> ($order[$b['id']] ?? PHP_INT_MAX));
    }
  });
}

function api_user_delete_playlist($request) {
  $playlists = api_get_user_playlists();
  $left = array_filter($playlists, fn($playlist) => $playlist['id'] !== $request['id']);
  if (count($left) < count($playlists)) {
    api_save_user_playlists($left);
  }
  return rest_ensure_response(['id' => $request['id']]);
}

function api_user_add_playlist_track($request) {
  $track = api_playlist_track($request->get_json_params());
  if (is_wp_error($track)) {
    return $track;
  }
  return api_change_playlist($request, function (&$playlist) use ($track) {
    return api_add_playlist_track($playlist, $track);
  });
}

function api_user_remove_playlist_track($request) {
  return api_change_playlist($request, function (&$playlist) use ($request) {
    $playlist['tracks'] = array_values(array_filter(
      $playlist['tracks'],
      fn($track) => $track['id'] !== $request['track']
    ));
  });
}

add_action('rest_api_init', function () {
  $routes = [
    ['/user/playlists', 'GET', 'api_user_get_playlists'],
    ['/user/playlists', 'POST', 'api_user_create_playlist'],
    ['/user/playlists/(?P<id>[a-f0-9]{12})', 'PUT', 'api_user_update_playlist'],
    ['/user/playlists/(?P<id>[a-f0-9]{12})', 'DELETE', 'api_user_delete_playlist'],
    ['/user/playlists/(?P<id>[a-f0-9]{12})/tracks', 'POST', 'api_user_add_playlist_track'],
    ['/user/playlists/(?P<id>[a-f0-9]{12})/tracks/(?P<track>[a-f0-9]{12})', 'DELETE', 'api_user_remove_playlist_track'],
  ];
  foreach ($routes as [$route, $method, $callback]) {
    register_rest_route('api', $route, [
      'methods' => $method,
      'callback' => $callback,
      'permission_callback' => 'api_permission_logged_in',
    ]);
  }
});
