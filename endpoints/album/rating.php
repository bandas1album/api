<?php

/** O que a pessoa fez neste álbum: a nota dela e as faixas que já ouviu. */
function api_album_get_mine($request) {
  $album = api_comment_album($request['slug']);
  if (!$album) {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }
  $user_id = get_current_user_id();
  $response = rest_ensure_response([
    'rating' => api_album_ratings_by($album->ID, [$user_id])[$user_id] ?? null,
    'heard' => api_album_heard_tracks($user_id, $album->ID),
  ]);
  $response->header('Cache-Control', 'private, no-store');
  return $response;
}

/** PUT dá ou troca a nota; DELETE tira. */
function api_album_save_rating($request) {
  global $wpdb;

  $album = api_comment_album($request['slug']);
  if (!$album) {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }

  $user_id = get_current_user_id();
  $mine = $request->get_method() === 'DELETE' ? null : (int) $request['rating'];
  $saved = $mine === null
    ? $wpdb->delete(api_ratings_table(), ['user_id' => $user_id, 'album_id' => $album->ID], ['%d', '%d'])
    : $wpdb->replace(api_ratings_table(), [
      'user_id' => $user_id,
      'album_id' => $album->ID,
      'rating' => $mine,
      'updated_at' => current_time('mysql', true),
    ], ['%d', '%d', '%d', '%s']);

  if ($saved === false) {
    return new WP_Error('error', api_text('Não foi possível salvar. Tente de novo.', 'We could not save it. Try again.'), ['status' => 500]);
  }

  api_edge_purge($album->post_name);
  // A média também vai para o Google, na página pronta do álbum.
  bandas_request_frontend_revalidate($album->ID, ['/album/' . $album->post_name]);

  return rest_ensure_response(['rating' => api_album_rating($album->ID), 'mine' => $mine]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/album/(?P<slug>[^/]+)/mine', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_album_get_mine',
    'permission_callback' => 'api_permission_logged_in',
  ]);

  // Janela curta: o limite só conta quem manda uma nota atrás da outra.
  $permission = function () {
    return api_comment_user_limit('album_rating', 30, 10);
  };
  register_rest_route('api', '/album/(?P<slug>[^/]+)/rating', [
    [
      'methods' => 'PUT',
      'callback' => 'api_album_save_rating',
      'permission_callback' => $permission,
      'args' => [
        'rating' => ['required' => true, 'type' => 'integer', 'minimum' => 0, 'maximum' => 10],
      ],
    ],
    [
      'methods' => WP_REST_Server::DELETABLE,
      'callback' => 'api_album_save_rating',
      'permission_callback' => $permission,
    ],
  ]);
});
