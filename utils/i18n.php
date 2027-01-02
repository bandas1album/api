<?php

/**
 * Idiomas da API. O WordPress é editado em português; com ?lang=en (ou es) as
 * respostas saem no idioma pedido. Sem o parâmetro, tudo continua em português.
 */

const API_LANGS = ['pt', 'en', 'es'];

/** Idiomas com campo de descrição próprio no cadastro do álbum. */
const BANDAS_DESCRIPTION_LANGS = ['en' => 'inglês', 'es' => 'espanhol'];

function api_lang($set = null) {
  static $lang = 'pt';
  if ($set !== null) {
    $lang = in_array($set, API_LANGS, true) ? $set : 'pt';
  }
  return $lang;
}

// Antes de qualquer rota (e dos limites de tentativas, que também respondem texto).
add_filter('rest_pre_dispatch', function ($result, $server, $request) {
  api_lang(sanitize_key((string) ($request['lang'] ?? '')));
  return $result;
}, 1, 3);

/** Escolhe o texto do idioma da requisição. */
function api_text($pt, $en) {
  if (api_lang() === 'pt') {
    return $pt;
  }
  return api_lang_data('texts')[$en] ?? $en;
}

/**
 * Textos de um idioma além de português e inglês, em data/lang/<idioma>.php:
 * ['texts' => [inglês => tradução], 'countries' => [slug => nome]].
 * O que faltar sai em inglês.
 */
function api_lang_data($key) {
  static $cache = [];
  $lang = api_lang();
  if (!isset($cache[$lang])) {
    $file = get_template_directory() . '/data/lang/' . $lang . '.php';
    $cache[$lang] = is_file($file) ? require $file : [];
  }
  return $cache[$lang][$key] ?? [];
}

/** Países em inglês, pelo slug do termo (que é em português). */
function api_countries_en() {
  return [
    'africa-do-sul' => 'South Africa', 'alemanha' => 'Germany', 'argentina' => 'Argentina',
    'australia' => 'Australia', 'austria' => 'Austria', 'belgica' => 'Belgium',
    'bolivia' => 'Bolivia', 'brasil' => 'Brazil', 'bulgaria' => 'Bulgaria',
    'camaroes' => 'Cameroon', 'canada' => 'Canada', 'chile' => 'Chile', 'china' => 'China',
    'colombia' => 'Colombia', 'coreia-do-sul' => 'South Korea', 'costa-rica' => 'Costa Rica',
    'croacia' => 'Croatia', 'cuba' => 'Cuba', 'dinamarca' => 'Denmark', 'egito' => 'Egypt',
    'equador' => 'Ecuador', 'escocia' => 'Scotland', 'eslovaquia' => 'Slovakia',
    'eslovenia' => 'Slovenia', 'espanha' => 'Spain', 'estados-unidos' => 'United States',
    'estonia' => 'Estonia', 'etiopia' => 'Ethiopia', 'filipinas' => 'Philippines',
    'finlandia' => 'Finland', 'franca' => 'France', 'gana' => 'Ghana', 'grecia' => 'Greece',
    'holanda' => 'Netherlands', 'hungria' => 'Hungary', 'india' => 'India',
    'indonesia' => 'Indonesia', 'inglaterra' => 'England', 'ira' => 'Iran',
    'irlanda' => 'Ireland', 'irlanda-do-norte' => 'Northern Ireland', 'islandia' => 'Iceland',
    'israel' => 'Israel', 'italia' => 'Italy', 'iugoslavia' => 'Yugoslavia',
    'jamaica' => 'Jamaica', 'japao' => 'Japan', 'letonia' => 'Latvia', 'libano' => 'Lebanon',
    'lituania' => 'Lithuania', 'luxemburgo' => 'Luxembourg', 'mali' => 'Mali',
    'marrocos' => 'Morocco', 'mexico' => 'Mexico', 'mocambique' => 'Mozambique',
    'nigeria' => 'Nigeria', 'noruega' => 'Norway', 'nova-zelandia' => 'New Zealand',
    'pais-de-gales' => 'Wales', 'panama' => 'Panama', 'paquistao' => 'Pakistan',
    'paraguai' => 'Paraguay', 'peru' => 'Peru', 'polonia' => 'Poland',
    'porto-rico' => 'Puerto Rico', 'portugal' => 'Portugal', 'quenia' => 'Kenya',
    'reino-unido' => 'United Kingdom', 'republica-tcheca' => 'Czech Republic',
    'romenia' => 'Romania', 'russia' => 'Russia', 'senegal' => 'Senegal', 'servia' => 'Serbia',
    'singapura' => 'Singapore', 'suecia' => 'Sweden', 'suica' => 'Switzerland',
    'tailandia' => 'Thailand', 'tchecoslovaquia' => 'Czechoslovakia', 'turquia' => 'Turkey',
    'ucrania' => 'Ukraine', 'uniao-sovietica' => 'Soviet Union', 'uruguai' => 'Uruguay',
    'venezuela' => 'Venezuela', 'zambia' => 'Zambia', 'zimbabue' => 'Zimbabwe',
  ];
}

/** Países no idioma da requisição; sem tradução, em inglês. */
function api_country_names() {
  return array_merge(api_countries_en(), api_lang_data('countries'));
}

/** Nome de gênero ou país no idioma da requisição. */
function api_term_title($slug, $name) {
  $name = api_decode_text($name);
  // Gênero cadastrado em minúsculas ("indie pop").
  $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
  if (api_lang() === 'pt') {
    return $name;
  }
  // Único gênero com nome em português; os outros já são internacionais.
  if ($slug === 'rock-alternativo') {
    return 'Alternative Rock';
  }
  return api_country_names()[$slug] ?? $name;
}

/** Slugs dos países cujo nome traduzido contém o termo buscado. */
function api_country_slugs_by_translated_name($q) {
  return array_keys(array_filter(api_country_names(), function ($name) use ($q) {
    return mb_stripos($name, $q) !== false;
  }));
}

/**
 * Texto do álbum. Fora do português: o campo do cadastro (description_en); sem
 * ele, a tradução que acompanha o tema. Sem nenhum dos dois fica vazio, para a
 * página não misturar idiomas.
 */
function api_album_description($post) {
  $lang = api_lang();
  if ($lang === 'pt') {
    return $post->post_content;
  }

  $custom = (string) get_post_meta($post->ID, 'description_' . $lang, true);
  if (trim($custom) !== '') {
    return $custom;
  }

  return api_album_bundled_description($post->post_name, $lang);
}

function api_album_bundled_description($slug, $lang) {
  static $texts = [];
  if (!isset($texts[$lang])) {
    $file = get_template_directory() . '/data/descriptions-' . $lang . '.php';
    $texts[$lang] = is_file($file) ? require $file : [];
  }
  return $texts[$lang][$slug] ?? '';
}
