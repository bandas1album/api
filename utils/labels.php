<?php

/**
 * Gravadoras. São só um texto no cadastro do álbum, então o endereço da página
 * sai do nome: grafias que diferem em maiúsculas ou pontuação caem na mesma.
 */

/** Nomes diferentes da mesma gravadora: endereço antigo => o que vale. */
const API_LABEL_ALIASES = ['columbia-records' => 'columbia'];

function api_label_slug($name) {
  $slug = sanitize_title(api_decode_text($name));
  return API_LABEL_ALIASES[$slug] ?? $slug;
}

/** Gravadoras dos álbuns em $rows, com as de mais álbuns primeiro. */
function api_count_labels(array $rows) {
  $items = [];
  foreach ($rows as $row) {
    $slug = api_label_slug($row['label']);
    if ($slug === '') {
      continue;
    }
    $items[$slug]['ids'][] = $row['id'];
    $items[$slug]['names'][$row['label']] = ($items[$slug]['names'][$row['label']] ?? 0) + 1;
  }

  $labels = [];
  foreach ($items as $slug => $item) {
    // Entre as grafias, vale a mais usada.
    arsort($item['names']);
    $labels[] = [
      'title' => (string) array_key_first($item['names']),
      'slug' => (string) $slug,
      'count' => count($item['ids']),
      'ids' => $item['ids'],
    ];
  }
  return api_insights_sort($labels);
}

/** Sem os ids, como vai nas respostas. */
function api_label_item(array $label) {
  unset($label['ids']);
  return $label;
}

/** @return array{title: string, slug: string, count: int, ids: int[]}|null */
function api_get_label_by_slug($slug) {
  $slug = API_LABEL_ALIASES[$slug] ?? $slug;
  foreach (api_count_labels(api_insights_rows()) as $label) {
    if ($label['slug'] === $slug) {
      return $label;
    }
  }
  return null;
}

/** Gravadoras cujo nome tem todas as palavras buscadas. */
function api_search_labels(array $words, $limit = 5) {
  $found = array_filter(api_count_labels(api_insights_rows()), function ($label) use ($words) {
    return api_search_matches($label['title'], $words);
  });
  return array_slice($found, 0, $limit);
}
