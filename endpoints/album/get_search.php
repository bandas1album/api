<?php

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
