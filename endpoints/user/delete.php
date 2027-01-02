<?php

/**
 * Esvazia e tira do ar os comentários da pessoa. Não apaga de vez para as
 * respostas dos outros continuarem no lugar; a lixeira do WordPress faz isso.
 */
function api_user_erase_comments($user_id) {
  global $wpdb;

  $ids = get_comments(['user_id' => $user_id, 'status' => 'any', 'fields' => 'ids']);
  $ids = array_merge($ids, get_comments(['user_id' => $user_id, 'status' => 'trash', 'fields' => 'ids']));
  $ids = array_merge($ids, get_comments(['user_id' => $user_id, 'status' => 'spam', 'fields' => 'ids']));

  foreach (array_unique(array_map('intval', $ids)) as $id) {
    wp_trash_comment($id);
    // Direto no banco: wp_update_comment() recusa comentário vazio.
    $wpdb->update($wpdb->comments, [
      'comment_content' => '',
      'comment_author' => '',
      'comment_author_email' => '',
      'comment_author_url' => '',
      'comment_author_IP' => '',
      'comment_agent' => '',
      'user_id' => 0,
    ], ['comment_ID' => $id]);
    clean_comment_cache($id);
  }

  foreach (API_COMMENT_VOTE_KEYS as $key) {
    delete_metadata('comment', 0, $key, $user_id, true);
  }
}

/**
 * Favoritos, ouvidos e playlists são metas do usuário e saem junto com ele.
 * Notas e tempo ouvido saem no `deleted_user` (utils/progress.php).
 */
function api_user_delete($request) {
  $user = wp_get_current_user();

  // Quem administra o site não apaga a própria conta por engano por aqui.
  if (user_can($user, 'edit_posts')) {
    return new WP_Error('error', api_text('Esta conta administra o site e só pode ser excluída no painel.', 'This account manages the site and can only be deleted in the dashboard.'), ['status' => 403]);
  }

  $check = api_check_current_password($user, $request['current_password']);
  if (is_wp_error($check)) {
    return $check;
  }

  // Álbuns que a pessoa enviou ficam no catálogo, em nome do site.
  $admins = get_users(['role' => 'administrator', 'orderby' => 'ID', 'number' => 1, 'fields' => 'ID']);
  if (!$admins) {
    return new WP_Error('error', api_text('Não foi possível excluir a conta. Tente de novo.', 'We could not delete the account. Try again.'), ['status' => 500]);
  }

  require_once ABSPATH . 'wp-admin/includes/user.php';
  api_user_erase_comments($user->ID);
  if (!wp_delete_user($user->ID, (int) $admins[0])) {
    return new WP_Error('error', api_text('Não foi possível excluir a conta. Tente de novo.', 'We could not delete the account. Try again.'), ['status' => 500]);
  }

  return rest_ensure_response(['deleted' => true]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/user', [
    'methods' => WP_REST_Server::DELETABLE,
    'callback' => 'api_user_delete',
    'permission_callback' => 'api_permission_own_account',
  ]);
});
