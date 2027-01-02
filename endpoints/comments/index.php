<?php

/**
 * Comentários dos álbuns, guardados como comentários do próprio WordPress: a
 * moderação é a de sempre (menu Comentários e Configurações > Discussão).
 *
 * O texto é guardado como foi digitado, com marcações simples (**negrito**,
 * *itálico*, > citação…). Nunca sai como HTML: quem formata é o site.
 */

const API_COMMENT_MAX_LENGTH = 3000;
const API_COMMENT_VOTE_KEYS = [1 => 'vote_up', -1 => 'vote_down'];

/** Limite por pessoa, e não por IP: só quem tem conta escreve. */
function api_comment_user_limit($action, $max, $window) {
  if (!is_user_logged_in()) {
    return false;
  }
  return api_rate_limit_key($action . '|user|' . get_current_user_id(), $max, $window);
}

/** @return WP_Post|null */
function api_comment_album($slug) {
  $posts = get_posts([
    'post_type' => 'album',
    'post_status' => 'publish',
    'name' => sanitize_title($slug),
    'posts_per_page' => 1,
  ]);
  return $posts[0] ?? null;
}

/**
 * Curtidas de vários comentários numa consulta só.
 *
 * @param int[] $ids
 * @return array<int, array{likes: int, dislikes: int, my_vote: int}>
 */
function api_comment_votes(array $ids) {
  global $wpdb;

  $ids = array_filter(array_map('absint', $ids));
  $votes = array_fill_keys($ids, ['likes' => 0, 'dislikes' => 0, 'my_vote' => 0]);
  if (!$ids) {
    return $votes;
  }

  $in = implode(',', $ids);
  $rows = $wpdb->get_results($wpdb->prepare(
    "SELECT comment_id, meta_key, COUNT(DISTINCT meta_value) AS total, MAX(meta_value = %s) AS mine
     FROM {$wpdb->commentmeta}
     WHERE comment_id IN ($in) AND meta_key IN ('vote_up', 'vote_down')
     GROUP BY comment_id, meta_key",
    (string) get_current_user_id()
  ));

  foreach ($rows as $row) {
    $up = $row->meta_key === API_COMMENT_VOTE_KEYS[1];
    $votes[(int) $row->comment_id][$up ? 'likes' : 'dislikes'] = (int) $row->total;
    if ((int) $row->mine && is_user_logged_in()) {
      $votes[(int) $row->comment_id]['my_vote'] = $up ? 1 : -1;
    }
  }
  return $votes;
}

/** Nome público. Quem usou o e-mail como nome não o tem exposto. */
function api_comment_author_name($comment) {
  $user = $comment->user_id ? get_userdata($comment->user_id) : null;
  $name = trim($user ? $user->display_name : (string) $comment->comment_author);
  return api_decode_text(is_email($name) ? strstr($name, '@', true) : $name);
}

/** @param WP_Comment $comment */
function api_comment_item($comment, array $votes, array $ratings) {
  $mine = is_user_logged_in() && (int) $comment->user_id === get_current_user_id();

  return [
    'id' => (int) $comment->comment_ID,
    'parent' => (int) $comment->comment_parent,
    'author' => [
      'name' => api_comment_author_name($comment),
      'avatar' => get_avatar_url($comment, ['size' => 80]) ?: null,
    ],
    'content' => htmlspecialchars_decode($comment->comment_content, ENT_QUOTES),
    'date' => mysql2date('c', $comment->comment_date_gmt . '+00:00', false),
    'mine' => $mine,
    'pending' => $comment->comment_approved !== '1',
    'deleted' => false,
    // Nota que quem escreveu deu ao álbum.
    'rating' => $ratings[(int) $comment->user_id] ?? null,
  ] + ($votes[(int) $comment->comment_ID] ?? ['likes' => 0, 'dislikes' => 0, 'my_vote' => 0]);
}

/** Lugar de um comentário apagado que ainda tem respostas. */
function api_comment_placeholder($id, $parent) {
  return [
    'id' => $id,
    'parent' => $parent,
    'author' => null,
    'content' => '',
    'date' => null,
    'mine' => false,
    'pending' => false,
    'deleted' => true,
    'rating' => null,
    'likes' => 0,
    'dislikes' => 0,
    'my_vote' => 0,
  ];
}

/** Lista plana, com `parent`: o site monta as conversas. */
function api_comments_get($request) {
  $album = api_comment_album($request['slug']);
  if (!$album) {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }

  $args = [
    'post_id' => $album->ID,
    'status' => 'approve',
    'type' => 'comment',
    'orderby' => 'comment_date_gmt',
    'order' => 'DESC',
    'number' => 500,
  ];
  // Quem escreveu vê o próprio comentário enquanto ele espera aprovação.
  if (is_user_logged_in()) {
    $args['include_unapproved'] = [get_current_user_id()];
  }

  $comments = get_comments($args);
  $votes = api_comment_votes(wp_list_pluck($comments, 'comment_ID'));

  $authors = wp_list_pluck($comments, 'user_id');
  $ratings = api_album_ratings_by($album->ID, $authors);
  cache_users(array_unique(array_filter(array_map('absint', $authors))));

  $items = [];
  foreach ($comments as $comment) {
    $items[(int) $comment->comment_ID] = api_comment_item($comment, $votes, $ratings);
  }
  $total = count($items);

  // Resposta a um comentário que saiu: mantém a conversa no lugar.
  foreach ($comments as $comment) {
    $parent_id = (int) $comment->comment_parent;
    while ($parent_id && !isset($items[$parent_id])) {
      $parent = get_comment($parent_id);
      $next = $parent ? (int) $parent->comment_parent : 0;
      $items[$parent_id] = api_comment_placeholder($parent_id, $next);
      $parent_id = $next;
    }
  }

  $response = rest_ensure_response(['data' => array_values($items), 'total' => $total]);
  $response->header('Cache-Control', 'private, no-store');
  return $response;
}

function api_comments_post($request) {
  $album = api_comment_album($request['slug']);
  if (!$album) {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }

  $content = trim(str_replace("\r\n", "\n", wp_check_invalid_utf8((string) $request['content'])));
  if ($content === '') {
    return new WP_Error('error', api_text('Escreva um comentário.', 'Write a comment.'), ['status' => 400]);
  }
  if (mb_strlen($content) > API_COMMENT_MAX_LENGTH) {
    return new WP_Error('error', api_text('O comentário está longo demais.', 'This comment is too long.'), ['status' => 400]);
  }

  $parent_id = absint($request['parent'] ?? 0);
  if ($parent_id) {
    $parent = get_comment($parent_id);
    if (!$parent || (int) $parent->comment_post_ID !== $album->ID || $parent->comment_approved !== '1') {
      return new WP_Error('error', api_text('Este comentário não está mais disponível.', 'This comment is no longer available.'), ['status' => 404]);
    }
  }

  // Depois da validação: um texto recusado não gasta o limite.
  $limit = api_comment_user_limit('comment', 10, 10 * MINUTE_IN_SECONDS);
  if (is_wp_error($limit)) {
    return $limit;
  }

  $user = wp_get_current_user();
  // wp_new_comment() aplica as regras do painel: moderação, termos bloqueados,
  // comentário repetido, intervalo mínimo e aviso por e-mail.
  $comment_id = wp_new_comment(wp_slash([
    'comment_post_ID' => $album->ID,
    'comment_parent' => $parent_id,
    'comment_content' => htmlspecialchars($content, ENT_NOQUOTES, 'UTF-8'),
    'comment_type' => 'comment',
    'user_id' => $user->ID,
    'comment_author' => $user->display_name,
    'comment_author_email' => $user->user_email,
    'comment_author_url' => '',
    // A conta já identifica quem escreveu: IP e navegador não são guardados.
    'comment_author_IP' => '',
    'comment_agent' => '',
  ]), true);

  if (is_wp_error($comment_id)) {
    $repeated = $comment_id->get_error_code() === 'comment_duplicate';
    return new WP_Error(
      'error',
      $repeated
        ? api_text('Você já enviou este comentário.', 'You have already posted this comment.')
        : api_text('Espere um pouco antes de comentar de novo.', 'Wait a moment before commenting again.'),
      ['status' => $repeated ? 409 : 429]
    );
  }

  $comment = get_comment($comment_id);
  if (in_array($comment->comment_approved, ['spam', 'trash'], true)) {
    return new WP_Error('error', api_text('Este comentário não pôde ser publicado.', 'This comment could not be published.'), ['status' => 403]);
  }

  $response = rest_ensure_response(api_comment_item($comment, [], api_album_ratings_by($album->ID, [$user->ID])));
  $response->set_status(201);
  return $response;
}

/** `vote`: 1 curte, -1 não curte, 0 desfaz. */
function api_comments_vote($request) {
  $comment = get_comment(absint($request['id']));
  $vote = (int) $request['vote'];
  $user_id = get_current_user_id();

  if (!$comment || $comment->comment_approved !== '1' || get_post_type($comment->comment_post_ID) !== 'album') {
    return new WP_Error('error', api_text('Este comentário não está mais disponível.', 'This comment is no longer available.'), ['status' => 404]);
  }
  if ((int) $comment->user_id === $user_id) {
    return new WP_Error('error', api_text('Você não pode avaliar o próprio comentário.', 'You cannot rate your own comment.'), ['status' => 403]);
  }

  $id = (int) $comment->comment_ID;
  foreach (API_COMMENT_VOTE_KEYS as $key) {
    delete_comment_meta($id, $key, $user_id);
  }
  if ($vote) {
    add_comment_meta($id, API_COMMENT_VOTE_KEYS[$vote], $user_id);
  }

  return rest_ensure_response(['id' => $id] + api_comment_votes([$id])[$id]);
}

function api_comments_delete($request) {
  $comment = get_comment(absint($request['id']));
  if (!$comment || (int) $comment->user_id !== get_current_user_id() || get_post_type($comment->comment_post_ID) !== 'album') {
    return new WP_Error('error', api_text('Este comentário não está mais disponível.', 'This comment is no longer available.'), ['status' => 404]);
  }

  wp_trash_comment($comment);
  return rest_ensure_response(['id' => (int) $comment->comment_ID]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/album/(?P<slug>[^/]+)/comments', [
    [
      'methods' => WP_REST_Server::READABLE,
      'callback' => 'api_comments_get',
      'permission_callback' => 'api_permission_public',
    ],
    [
      'methods' => WP_REST_Server::CREATABLE,
      'callback' => 'api_comments_post',
      'permission_callback' => 'api_permission_logged_in',
    ],
  ]);

  register_rest_route('api', '/comments/(?P<id>\d+)/vote', [
    'methods' => 'PUT',
    'callback' => 'api_comments_vote',
    'permission_callback' => function () {
      return api_comment_user_limit('comment_vote', 60, 10 * MINUTE_IN_SECONDS);
    },
    'args' => [
      'vote' => ['required' => true, 'type' => 'integer', 'enum' => [-1, 0, 1]],
    ],
  ]);

  register_rest_route('api', '/comments/(?P<id>\d+)', [
    'methods' => WP_REST_Server::DELETABLE,
    'callback' => 'api_comments_delete',
    'permission_callback' => 'api_permission_logged_in',
  ]);
});
