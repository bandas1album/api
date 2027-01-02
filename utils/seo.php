<?php

/**
 * Decodifica entidades HTML para JSON (ex.: R&amp;B → R&B).
 */
function api_decode_text($text) {
  return html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function api_join_list(array $items) {
  $and = api_text(' e ', ' and ');
  $items = array_values(array_filter(array_map('trim', $items)));
  $count = count($items);

  if ($count === 0) {
    return '';
  }

  if ($count === 1) {
    return $items[0];
  }

  if ($count === 2) {
    return $items[0] . $and . $items[1];
  }

  $last = array_pop($items);
  return implode(', ', $items) . $and . $last;
}

function api_get_album_meta_description($album_id) {
  $title = api_decode_text(get_the_title($album_id));
  $artist = api_decode_text(get_post_meta($album_id, 'artist', true) ?: '');
  $released = get_post_meta($album_id, 'released', true);
  $year = api_released_to_year($released) ?: '';

  $genres = [];
  $genre_terms = get_the_terms($album_id, 'genre');

  if ($genre_terms && !is_wp_error($genre_terms)) {
    foreach ($genre_terms as $term) {
      $genres[] = api_term_title($term->slug, $term->name);
    }
  }

  $genres_str = api_join_list($genres);

  return sprintf(
    api_text(
      '%s é o único álbum de %s, lançado em %s. Conheça e saiba onde ouvir e comprar essa pérola de %s no Bandas 1 Álbum.',
      '%s is the only album by %s, released in %s. Discover this %s gem, see the tracklist and find out where to listen on One Album Bands.'
    ),
    $title,
    $artist,
    $year,
    $genres_str
  );
}

/**
 * YouTube / Spotify playlist URLs stored on genre or country terms.
 *
 * @return array{youtube: ?string, spotify: ?string}
 */
function api_get_term_playlists($term_id) {
  $youtube = get_term_meta($term_id, 'playlist_youtube', true);
  $spotify = get_term_meta($term_id, 'playlist_spotify', true);

  return [
    'youtube' => $youtube ? (string) $youtube : null,
    'spotify' => $spotify ? (string) $spotify : null,
  ];
}

function api_get_genre_meta_description($genre_name) {
  return sprintf(
    api_text(
      'Descubra álbuns de %s de bandas e artistas que lançaram apenas um álbum na carreira. Conheça essas pérolas no Bandas 1 Álbum.',
      'Discover %s albums by bands and artists who released only one album in their career. Find hidden gems on One Album Bands.'
    ),
    api_decode_text($genre_name)
  );
}

function api_get_year_meta_description($year) {
  return sprintf(
    api_text(
      'Descubra álbuns lançados em %s por bandas e artistas que deixaram apenas um álbum na carreira. Conheça essas pérolas no Bandas 1 Álbum.',
      'Discover albums released in %s by bands and artists who never made a second one. Find hidden gems on One Album Bands.'
    ),
    $year
  );
}

/** "the Netherlands", "the United States": só dentro de frases em inglês. */
function api_country_in_sentence($name) {
  $with_article = ['Czech Republic', 'Netherlands', 'Philippines', 'Soviet Union', 'United Kingdom', 'United States'];
  return in_array($name, $with_article, true) ? 'the ' . $name : $name;
}

function api_get_country_meta_description($country_name) {
  return sprintf(
    api_text(
      'Descubra álbuns lançados em %s por bandas e artistas que deixaram apenas um álbum na carreira. Conheça essas pérolas no Bandas 1 Álbum.',
      'Discover albums released in %s by bands and artists who never made a second one. Find hidden gems on One Album Bands.'
    ),
    api_country_in_sentence(api_decode_text($country_name))
  );
}

function api_get_label_meta_description($label_name) {
  return sprintf(
    api_text(
      'Descubra álbuns lançados pela gravadora %s, de bandas e artistas que deixaram apenas um álbum na carreira. Conheça essas pérolas no Bandas 1 Álbum.',
      'Discover albums released on %s by bands and artists who never made a second one. Find hidden gems on One Album Bands.'
    ),
    api_decode_text($label_name)
  );
}

function api_get_person_meta_description($person_name) {
  return sprintf(
    api_text(
      'Descubra álbuns em que %s participou. Bandas e artistas que lançaram apenas um álbum na carreira. Conheça essas pérolas no Bandas 1 Álbum.',
      'Discover the albums %s played on or worked on, by bands and artists who released only one album. Find hidden gems on One Album Bands.'
    ),
    api_decode_text($person_name)
  );
}

function api_get_home_meta() {
  $content = '';

  if (get_option('show_on_front') === 'page') {
    $page_id = (int) get_option('page_on_front');

    if ($page_id) {
      $page = get_post($page_id);

      if ($page) {
        $content = $page->post_content;
      }
    }
  }

  return [
    // A página inicial do WordPress é escrita em português.
    'content' => api_text($content, ''),
    'description' => '',
  ];
}
