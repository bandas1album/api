<?php

/**
 * Álbuns parecidos, a partir da versão enxuta do acervo usada nos números.
 *
 * Gênero em comum é o que mais conta, e um gênero raro vale mais que um comum.
 * País igual e ano próximo desempatam; alguém em comum nos créditos pesa muito.
 *
 * @return int[] IDs, do mais parecido para o menos
 */
function api_similar_album_ids($album_id, $limit = 6) {
  $rows = api_insights_rows();
  $current = null;
  $genre_count = [];

  foreach ($rows as $row) {
    if ($row['id'] === (int) $album_id) {
      $current = $row;
    }
    foreach ($row['genres'] as $slug => $title) {
      $genre_count[$slug] = ($genre_count[$slug] ?? 0) + 1;
    }
  }

  if (!$current) {
    return [];
  }

  $total = count($rows);
  $scores = [];

  foreach ($rows as $row) {
    if ($row['id'] === $current['id']) {
      continue;
    }

    $score = 0;
    foreach (array_intersect_key($current['genres'], $row['genres']) as $slug => $title) {
      $score += 1 + log($total / $genre_count[$slug]);
    }
    if (array_intersect_key($current['countries'], $row['countries'])) {
      $score += 1;
    }
    $score += 5 * count(array_intersect($current['people'], $row['people']));

    // Só a época em comum não faz dois álbuns parecidos.
    if (!$score) {
      continue;
    }

    if ($current['year'] && $row['year']) {
      $score += max(0, 1 - abs($current['year'] - $row['year']) / 10);
    }
    $scores[$row['id']] = $score;
  }

  // Empate: ordem fixa, mas diferente para cada álbum, para variar as sugestões.
  $ids = array_keys($scores);
  usort($ids, function ($a, $b) use ($scores, $album_id) {
    return $scores[$b] <=> $scores[$a]
      ?: crc32($album_id . '-' . $a) <=> crc32($album_id . '-' . $b);
  });

  return array_slice($ids, 0, $limit);
}

/** Álbuns parecidos no formato dos cards das listagens. */
function api_similar_albums($album_id, $limit = 6) {
  $ids = api_similar_album_ids($album_id, $limit);
  if (!$ids) {
    return [];
  }

  $posts = get_posts([
    'post_type' => 'album',
    'post_status' => 'publish',
    'post__in' => $ids,
    'orderby' => 'post__in',
    'posts_per_page' => $limit,
  ]);

  // O carrossel do celular mostra o gênero embaixo da capa.
  return array_map(function ($item, $post) {
    $genres = get_the_terms($post->ID, 'genre');
    $item['genres'] = array_map(function ($genre) {
      return ['title' => api_term_title($genre->slug, $genre->name), 'slug' => $genre->slug];
    }, is_array($genres) ? $genres : []);
    return $item;
  }, api_album_list_items($posts), $posts);
}
