<?php

/**
 * Pérola do dia: um álbum por dia, igual para todo mundo, das 8h às 7h59 do dia
 * seguinte (horário de Brasília). Fica gravada, então cadastrar ou tirar um
 * álbum não troca a pérola no meio do dia, e nenhum repete até todos saírem.
 */
const API_PEARL_OPTION = 'api_pearl';
const API_PEARL_HOUR = 8;

/** Início da pérola que vale em $time. */
function api_pearl_start($time = null) {
  $now = (new DateTimeImmutable('@' . ($time ?? time())))->setTimezone(new DateTimeZone('America/Sao_Paulo'));
  $start = $now->setTime(API_PEARL_HOUR, 0);
  return $start > $now ? $start->modify('-1 day') : $start;
}

/** Pode ser pérola: está no ar e tem capa. */
function api_pearl_post($id) {
  $post = get_post($id);
  return $post && $post->post_type === 'album' && $post->post_status === 'publish' && get_post_meta($id, 'cover', true)
    ? $post
    : null;
}

function api_pearl_id(array $rows, $time = null) {
  $day = api_pearl_start($time)->format('Y-m-d');
  $saved = get_option(API_PEARL_OPTION);
  $saved = is_array($saved) ? $saved : [];

  if (($saved['day'] ?? '') === $day && api_pearl_post($saved['id'] ?? 0)) {
    return (int) $saved['id'];
  }

  $ids = array_column($rows, 'id');
  $used = array_values(array_intersect($saved['used'] ?? [], $ids));
  $last = (int) ($saved['id'] ?? 0);

  // Na segunda volta já dá para repetir, menos a de ontem.
  foreach ([array_diff($ids, $used), array_diff($ids, [$last])] as $round => $left) {
    // Sorteio pela data: dois acessos ao mesmo tempo às 8h escolhem o mesmo álbum.
    $order = [];
    foreach ($left as $id) {
      $order[$id] = md5($day . '|' . $id);
    }
    asort($order);

    foreach (array_keys($order) as $id) {
      if (api_pearl_post($id)) {
        update_option(API_PEARL_OPTION, [
          'day' => $day,
          'id' => $id,
          'used' => $round === 0 ? [...$used, $id] : [$id],
        ], false);
        return $id;
      }
    }
  }

  return null;
}

/** @return array|null Álbum da pérola e `until`, quando ela troca. */
function api_get_pearl() {
  $rows = api_insights_rows();
  $id = api_pearl_id($rows);
  if (!$id) {
    return null;
  }

  $row = array_column($rows, null, 'id')[$id];
  $album = api_album_list_items([get_post($id)])[0];
  return [
    'year' => $row['year'] ?: null,
    // Só o nome: na lista de álbuns o país é um objeto com endereço.
    'country' => $album['country']['title'] ?? null,
    'genres' => array_map('api_term_title', array_keys($row['genres']), $row['genres']),
    'tracks' => $row['tracks'],
    'until' => api_pearl_start()->modify('+1 day')->format('c'),
  ] + $album;
}
