<?php

/** Álbuns que o usuário logado marcou como favoritos ou ouvidos, do mais recente ao mais antigo. */
function api_user_get_albums($request) {
  $type = sanitize_key($request['type'] ?? 'favorited');
  if (!in_array($type, ['favorited', 'listened'], true)) {
    return new WP_Error('error', api_text('Tipo inválido.', 'Invalid type.'), ['status' => 400]);
  }

  $pagination = api_sanitize_pagination($request, 30);
  $ids = get_user_meta(get_current_user_id(), "{$type}_albums", true);
  $ids = is_array($ids) ? array_reverse(array_values(array_filter(array_map('absint', $ids)))) : [];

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

  return rest_ensure_response([
    'data' => api_album_list_items($posts),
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
