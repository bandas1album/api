<?php

/**
 * Álbuns que o usuário logado marcou como favoritos ou ouvidos, começou a ouvir
 * (`started`) ou avaliou (`rated`), do mais recente ao mais antigo.
 */
function api_user_get_albums($request) {
  $type = sanitize_key($request['type'] ?? 'favorited');
  if (!in_array($type, ['favorited', 'listened', 'started', 'rated'], true)) {
    return new WP_Error('error', api_text('Tipo inválido.', 'Invalid type.'), ['status' => 400]);
  }

  $pagination = api_sanitize_pagination($request, 30);
  $user_id = get_current_user_id();
  // Por álbum: a nota dada, ou quantas faixas já foram ouvidas.
  $values = [];
  if ($type === 'started' || $type === 'rated') {
    $values = $type === 'rated' ? api_user_rated_albums($user_id) : api_user_started_albums($user_id);
    $ids = array_keys($values);
  } else {
    $ids = get_user_meta($user_id, "{$type}_albums", true);
    $ids = is_array($ids) ? array_reverse(array_values(array_filter(array_map('absint', $ids)))) : [];
  }

  $posts = [];
  $total = 0;
  $total_pages = 0;

  // post__in vazio faria o WP_Query devolver todos os álbuns.
  if ($ids) {
    $query = new WP_Query([
      'post_type' => 'album',
      'post_status' => 'publish',
      'post__in' => $ids,
      'orderby' => 'post__in',
      'posts_per_page' => $pagination['per_page'],
      'paged' => $pagination['page'],
    ]);
    $posts = $query->posts;
    $total = (int) $query->found_posts;
    $total_pages = (int) $query->max_num_pages;
  }

  $items = api_album_list_items($posts);
  if ($values) {
    foreach ($posts as $index => $post) {
      $value = $values[(int) $post->ID];
      if ($type === 'rated') {
        $items[$index]['my_rating'] = $value;
      } else {
        $items[$index]['heard'] = [
          'tracks' => $value,
          'total' => count(api_normalize_album_tracklist(get_post_meta($post->ID, 'tracklist', true))),
        ];
      }
    }
  }

  return rest_ensure_response([
    'data' => $items,
    'meta' => [
      'pagination' => [
        'page' => $pagination['page'],
        'per_page' => $pagination['per_page'],
        'total_pages' => $total_pages,
        'total_items' => $total,
      ],
    ],
  ]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/user/albums', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_user_get_albums',
    'permission_callback' => 'api_permission_logged_in',
  ]);
});
