<?php

/**
 * Conta da própria pessoa: mudar o nome, trocar a senha e excluir.
 *
 * Trocar a senha e excluir pedem a senha atual: a sessão aberta num aparelho
 * emprestado não basta.
 */

const API_USER_NAME_MAX = 60;

/** Limite por pessoa, para ninguém testar senhas com uma sessão roubada. */
function api_permission_own_account() {
  if (!is_user_logged_in()) {
    return false;
  }
  return api_rate_limit_key('account|user|' . get_current_user_id(), 10, 900);
}

/** @return true|WP_Error */
function api_check_current_password($user, $password) {
  if (wp_check_password((string) $password, $user->user_pass, $user->ID)) {
    return true;
  }
  return new WP_Error('error', api_text('A senha atual não confere.', 'Your current password is incorrect.'), ['status' => 403]);
}

/** Recebe `name`, ou `password` com `current_password`. */
function api_user_update($request) {
  $user = wp_get_current_user();

  if ($request['name'] !== null) {
    $name = trim(sanitize_text_field((string) $request['name']));
    if ($name === '') {
      return new WP_Error('error', api_text('Informe o seu nome.', 'Enter your name.'), ['status' => 400]);
    }
    $updated = wp_update_user([
      'ID' => $user->ID,
      'display_name' => mb_substr($name, 0, API_USER_NAME_MAX),
    ]);
    if (is_wp_error($updated)) {
      return new WP_Error('error', api_text('Não foi possível salvar. Tente de novo.', 'We could not save it. Try again.'), ['status' => 500]);
    }
  }

  if ($request['password'] !== null) {
    $password = (string) $request['password'];
    if (strlen($password) < 8) {
      return new WP_Error('error', api_text('A senha deve ter pelo menos 8 caracteres.', 'Your password must have at least 8 characters.'), ['status' => 400]);
    }
    $check = api_check_current_password($user, $request['current_password']);
    if (is_wp_error($check)) {
      return $check;
    }
    wp_set_password($password, $user->ID);
  }

  return rest_ensure_response(['name' => api_decode_text(get_userdata($user->ID)->display_name)]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/user', [
    'methods' => 'PATCH',
    'callback' => 'api_user_update',
    'permission_callback' => 'api_permission_own_account',
  ]);
});
