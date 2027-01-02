<?php

function api_album_get_by_slug($request) {
  $slug = sanitize_title($request['slug'] ?? '');

  if ($slug === '') {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }

  $album = get_page_by_path($slug, OBJECT, 'album');

  if (!$album || $album->post_status !== 'publish') {
    return new WP_Error('error', api_text('Álbum não encontrado', 'Album not found'), ['status' => 404]);
  }

  $cover = get_post_meta($album->ID, 'cover', true);
  $cover_src = $cover ? wp_get_attachment_image_src($cover, 'large') : null;
  $cover_url = is_array($cover_src) ? $cover_src[0] : null;

  $genres = [];
  $genre_terms = get_the_terms($album->ID, 'genre');
  if (is_array($genre_terms)) {
    foreach ($genre_terms as $genre) {
      $genres[] = [
        'title' => api_term_title($genre->slug, $genre->name),
        'slug' => $genre->slug,
      ];
    }
  }

  $country = null;
  $country_terms = get_the_terms($album->ID, 'country');
  if (is_array($country_terms) && !empty($country_terms)) {
    $first = $country_terms[0];
    $country = [
      'title' => api_term_title($first->slug, $first->name),
      'slug' => $first->slug,
    ];
  }

  // Álbuns antigos ainda podem ter o link de download salvo no meta; nunca expor.
  $links = json_decode(get_post_meta($album->ID, 'links', true));
  if (is_object($links)) {
    unset($links->download);
    if (!empty($links->amazon)) {
      $links->amazon = api_shop_link($links->amazon) ?: null;
    }
  }

  $author = get_userdata($album->post_author);
  $spotify_embed = api_normalize_spotify_embed(get_post_meta($album->ID, 'spotify_embed', true));

  $response = [
    'id' => $album->ID,
    'author' => $author ? api_decode_text($author->display_name) : '',
    'title' => api_decode_text($album->post_title),
    'description' => api_album_description($album),
    'meta_description' => api_get_album_meta_description($album->ID),
    'cover' => $cover_url,
    'cover_webp' => api_album_webp_url($album->ID, 'large'),
    'artist' => api_decode_text(get_post_meta($album->ID, 'artist', true)),
    'genres' => $genres,
    'released' => get_post_meta($album->ID, 'released', true),
    'country' => $country,
    'label' => api_decode_text(get_post_meta($album->ID, 'label', true)),
    'label_slug' => api_label_slug(get_post_meta($album->ID, 'label', true)),
    'links' => $links,
    'spotify_embed' => $spotify_embed !== '' ? $spotify_embed : null,
    'tracklist' => api_normalize_album_tracklist(get_post_meta($album->ID, 'tracklist', true)),
    'credits' => api_normalize_album_credits(get_post_meta($album->ID, 'credits', true), true),
    'similar' => api_similar_albums($album->ID),
    'rating' => api_album_rating($album->ID),
  ];

  return rest_ensure_response($response);
}

add_action('rest_api_init', function () {
  // Qualquer caractere: há endereço com "¾".
  register_rest_route('api', '/album/(?P<slug>[^/]+)', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_album_get_by_slug',
    'permission_callback' => 'api_permission_public',
  ]);
});
