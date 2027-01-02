<?php
// Links de compra: só Amazon e Mercado Livre, sempre com código de afiliado.

// ID de afiliado, válido na Amazon brasileira.
const BANDAS_AMAZON_TAG = 'bandas1album-20';

// Links curtos copiados sem código de afiliado => endereço completo do produto.
const BANDAS_AMAZON_SHORT_LINKS = [
  'https://amzn.eu/d/3vmikVw' => 'https://www.amazon.co.uk/dp/B00MQX8TXE',
  'https://a.co/d/5mJbf5z' => 'https://www.amazon.com.br/dp/B09CSS5GW7',
  'https://a.co/d/hGSqsog' => 'https://www.amazon.com.br/dp/B000HOJCJ4',
  'https://a.co/d/6olwO5K' => 'https://www.amazon.com.br/dp/B06XXKZK8C',
  'https://a.co/d/0RM9wn1' => 'https://www.amazon.com.br/dp/B00N4819C8',
  'https://a.co/d/creGLkH' => 'https://www.amazon.com.br/dp/B084RG2RFC',
  'https://a.co/d/gP66DYu' => 'https://www.amazon.com.br/dp/B00447G2NY',
  'https://a.co/d/9BYlGBp' => 'https://www.amazon.com.br/dp/B001B2KUHO',
];

// Produtos cadastrados com link da Amazon de outro país que também existem na
// brasileira, a única em que o código rende comissão (conferidos em 02/01/2027).
const BANDAS_AMAZON_BR_PRODUCTS = [
  'B000025ARY', 'B00005ARRS', 'B000E8M5P6', 'B000J4QPYC', 'B00164POKK',
  'B002BADP36', 'B002Q4RU6A', 'B0039KHZ7Y', 'B003L0TAAC', 'B004LOB98S',
  'B0086718RS', 'B008FVJ192', 'B00AO06MM6', 'B00GWWL0PY', 'B00JC169WG',
  'B00XD8FG14', 'B019LJN2QO', 'B01AIRIDZS', 'B01EMFBS8G', 'B07989QN51',
  'B07XH4M1BL', 'B082321YYR', 'B08GPGCY2C',
];

/**
 * Devolve o link pronto para o site, ou '' quando a loja não é permitida.
 * Links que já têm código de afiliado, e os curtos gerados no painel de
 * afiliados (amzn.to, link.amazon, meli.la), ficam como estão.
 */
function api_shop_link($url)
{
  $url = trim((string) $url);
  $url = BANDAS_AMAZON_SHORT_LINKS[$url] ?? $url;
  $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

  if (preg_match('/^(amzn\.to|amzn\.eu|a\.co|link\.amazon|meli\.la|([a-z0-9-]+\.)*mercadoli[vb]re\.com(\.[a-z]{2})?)$/', $host)) {
    return $url;
  }
  if (!preg_match('/^([a-z0-9-]+\.)*amazon\.(com|[a-z]{2}|com?\.[a-z]{2})$/', $host)) {
    return '';
  }

  parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
  if (!empty($query['tag'])) {
    return $url;
  }

  if (preg_match('#/(?:dp|gp/product)/([A-Z0-9]{10})(?:[/?]|$)#', $url, $match)) {
    if (in_array($match[1], BANDAS_AMAZON_BR_PRODUCTS, true)) {
      $host = 'www.amazon.com.br';
    }
    return 'https://' . $host . '/dp/' . $match[1] . '?tag=' . BANDAS_AMAZON_TAG;
  }

  return add_query_arg('tag', BANDAS_AMAZON_TAG, $url);
}
