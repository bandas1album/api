<?php

function api_user_post($request) {
  $email = sanitize_email($request['email'] ?? '');
  $username = sanitize_user($request['username'] ?? '', true);
  $name = sanitize_text_field($request['name'] ?? '');
  $password = (string) ($request['password'] ?? '');

  if (empty($email) || empty($username) || empty($password) || empty($name)) {
    return new WP_Error('error', api_text('Preencha todos os campos obrigatórios para concluir o cadastro.', 'Fill in all the required fields to sign up.'), ['status' => 406]);
  }

  if (strlen($password) < 8) {
    return new WP_Error('error', api_text('A senha deve ter pelo menos 8 caracteres.', 'Your password must have at least 8 characters.'), ['status' => 406]);
  }

  if (username_exists($username) || email_exists($email)) {
    return new WP_Error('error', api_text('E-mail ou usuário já cadastrado.', 'This email or username is already registered.'), ['status' => 403]);
  }

  $user_id = wp_insert_user([
    'user_login' => $username,
    'user_email' => $email,
    'user_pass' => $password,
    'display_name' => $name,
    'role' => 'subscriber',
  ]);

  if (is_wp_error($user_id)) {
    return $user_id;
  }

  return rest_ensure_response([
    'id' => $user_id,
    'message' => api_text('Usuário criado com sucesso', 'Account created'),
  ]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/user', [
    'methods' => WP_REST_Server::CREATABLE,
    'callback' => 'api_user_post',
    'permission_callback' => 'api_permission_auth_sensitive',
  ]);
});
