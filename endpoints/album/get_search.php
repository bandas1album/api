<?php

/** Texto para comparar: sem acento, em minúsculas e com os "u00e3" antigos refeitos. */
function api_search_normalize($text) {
  $text = preg_replace_callback('/u((?:00[0-9a-f]|20[0-9a-f])[0-9a-f])/i', function ($m) {
    return mb_chr(hexdec($m[1]), 'UTF-8') ?: $m[0];
  }, api_decode_text($text));
  return mb_strtolower(remove_accents($text));
}

/** Todas as palavras aparecem no texto? */
function api_search_matches($text, array $words) {
  $text = api_search_normalize($text);
  foreach ($words as $word) {
    if (!str_contains($text, $word)) {
      return false;
    }
  }
  return true;
}

/** Pessoas creditadas em álbuns publicados, com as de mais álbuns primeiro. */
function api_search_people(array $words, $limit = 5) {
  global $wpdb;

  $where = '';
  foreach ($words as $word) {
    $where .= $wpdb->prepare(' AND person.post_title LIKE %s', '%' . $wpdb->esc_like($word) . '%');
  }

  return $wpdb->get_results($wpdb->prepare("
    SELECT person.post_title AS title, person.post_name AS slug
    FROM {$wpdb->posts} person
    INNER JOIN {$wpdb->postmeta} credit
      ON credit.meta_key = 'credit_person_id' AND credit.meta_value = person.ID
    INNER JOIN {$wpdb->posts} album
      ON album.ID = credit.post_id AND album.post_type = 'album' AND album.post_status = 'publish'
    WHERE person.post_type = 'person' AND person.post_status = 'publish' $where
    GROUP BY person.ID
    ORDER BY COUNT(DISTINCT album.ID) DESC, person.post_title ASC
    LIMIT %d
  ", $limit));
}

/** Faixas de álbuns publicados cujo nome tem todas as palavras. */
function api_search_tracks(array $words, $limit = 5) {
  global $wpdb;

  $albums = $wpdb->get_results("
    SELECT album.post_name AS slug, tracks.meta_value AS tracklist, artist.meta_value AS artist
    FROM {$wpdb->posts} album
    INNER JOIN {$wpdb->postmeta} tracks ON tracks.post_id = album.ID AND tracks.meta_key = 'tracklist'
    LEFT JOIN {$wpdb->postmeta} artist ON artist.post_id = album.ID AND artist.meta_key = 'artist'
    WHERE album.post_type = 'album' AND album.post_status = 'publish'
    ORDER BY album.post_title ASC
  ");

  $found = [];
  foreach ($albums as $album) {
    // Descarta logo os álbuns sem a palavra; só os outros passam pela leitura completa.
    if (!api_search_matches($album->tracklist, $words)) {
      continue;
    }
    foreach (api_normalize_album_tracklist($album->tracklist) as $track) {
      if (api_search_matches($track['name'], $words)) {
        $found[] = [
          'title' => $track['name'],
          'artist' => api_decode_text($album->artist),
          'slug' => $album->slug,
        ];
        if (count($found) >= $limit) {
          return $found;
        }
      }
    }
  }
  return $found;
}

function api_album_get_search($request) {
  $q = sanitize_text_field($request['q'] ?? '');

  $response = [
    'data' => [],
  ];

  if ($q === '' || mb_strlen($q) < 2) {
    return rest_ensure_response($response);
  }

  if (mb_strlen($q) > 100) {
    $q = mb_substr($q, 0, 100);
  }

  $args = [
    'post_type' => 'album',
    'post_status' => 'publish',
    'posts_per_page' => 5,
    's' => $q,
    'no_found_rows' => true,
  ];

  $words = array_slice(preg_split('/\s+/u', api_search_normalize($q), -1, PREG_SPLIT_NO_EMPTY), 0, 8);

  $genres = get_terms([
    'taxonomy' => 'genre',
    'name__like' => $q,
    'hide_empty' => true,
    'number' => 5,
  ]);

  $countries = get_terms([
    'taxonomy' => 'country',
    'name__like' => $q,
    'hide_empty' => true,
    'number' => 5,
  ]);

  // "Germany" também encontra Alemanha.
  $english = api_country_slugs_by_translated_name($q);
  if ($english && !is_wp_error($countries)) {
    $countries = array_merge($countries, get_terms([
      'taxonomy' => 'country',
      'slug' => $english,
      'hide_empty' => true,
      'exclude' => wp_list_pluck($countries, 'term_id'),
    ]));
    $countries = array_slice($countries, 0, 5);
  }

  $albums = new WP_Query($args);

  while ($albums->have_posts()) {
    $albums->the_post();
    $post_id = get_the_ID();

    $response['data']['albums'][] = [
      'title' => api_decode_text(get_the_title()),
      'artist' => api_decode_text(get_post_meta($post_id, 'artist', true)),
      'slug' => get_post_field('post_name', $post_id),
    ];
  }
  wp_reset_postdata();

  $people = $words ? api_search_people($words) : [];
  foreach ($people as $person) {
    $response['data']['people'][] = [
      'title' => api_decode_text($person->title),
      'slug' => $person->slug,
    ];
  }

  foreach ($words ? api_search_labels($words) : [] as $label) {
    $response['data']['labels'][] = [
      'title' => $label['title'],
      'slug' => $label['slug'],
    ];
  }

  // Com menos de 3 letras, quase toda faixa serviria.
  $tracks = mb_strlen($q) >= 3 && $words ? api_search_tracks($words) : [];
  if ($tracks) {
    $response['data']['tracks'] = $tracks;
  }

  if (!is_wp_error($genres)) {
    foreach ($genres as $genre) {
      $response['data']['genres'][] = [
        'title' => api_term_title($genre->slug, $genre->name),
        'slug' => $genre->slug,
      ];
    }
  }

  if (!is_wp_error($countries)) {
    foreach ($countries as $country) {
      $response['data']['countries'][] = [
        'title' => api_term_title($country->slug, $country->name),
        'slug' => $country->slug,
      ];
    }
  }

  return rest_ensure_response($response);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/albums/search', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_album_get_search',
    'permission_callback' => 'api_permission_rate_limited_public',
  ]);
});
