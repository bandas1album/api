<?php
/**
 * Importador de álbuns em lote — cole este bloco no functions.php do tema
 * (ou, melhor ainda, salve como bandas-importer.php dentro do tema e faça
 *  um `require_once get_stylesheet_directory() . '/bandas-importer.php';`
 *  no functions.php, pra não deixar o functions.php gigante).
 *
 * Cria uma página em Ferramentas > Importar Álbuns onde você sobe um CSV
 * e o processamento roda em lotes via AJAX, com barra de progresso.
 */

// ============================================================
// CONFIG — ajuste os nomes de coluna se sua planilha usar outros
// ============================================================
if ( ! defined( 'BANDAS_IMPORT_POST_TYPE' ) ) {
	define( 'BANDAS_IMPORT_POST_TYPE', 'album' ); // confirme o slug do seu CPT
}
if ( ! defined( 'BANDAS_IMPORT_BATCH_SIZE' ) ) {
	define( 'BANDAS_IMPORT_BATCH_SIZE', 5 ); // linhas processadas por requisição AJAX
}

function bandas_import_column_map() {
	return array(
		'title'     => 'Álbum',
		'artist'    => 'Artista',
		'released'  => 'Ano',
		'label'     => 'Gravadora',
		'genre'     => 'Gênero',      // separado por ; ou ,
		'country'   => 'País',
		'cover_url' => 'Capa (URL)',
		'tracklist' => 'Faixas',
		'credits'   => 'Créditos',    // lista em JSON; usada com Completar = "créditos" ou "cadastro"
		'description'    => 'Descrição',
		'description_en' => 'Descrição em inglês',
		'description_es' => 'Descrição em espanhol',
		'old_text'  => 'Texto atual', // com Completar = "corrigir descrição" "corrigir créditos" ou "trocar faixas": assinatura do que será trocado
		'amazon'    => 'Afiliado',    // a chave precisa bater com links.amazon
		'deezer'    => 'Deezer',
		'lastfm'    => 'Last.fm',
		'spotify'   => 'Spotify',
		'youtube'   => 'Youtube',
		'wikipedia' => 'Wikipedia',
		'status'    => 'Situação',     // "rascunho" não publica; vazio publica. Com Completar = "cadastro", só "publicar" publica
		'old_video' => 'Youtube atual', // com Completar = "trocar vídeo": só troca se o link no cadastro for este
		// Com Completar = "corrigir cadastro": as colunas de sempre trazem o valor atual; estas, o certo
		'new_title'    => 'Álbum novo',
		'new_released' => 'Ano novo',
		'new_label'    => 'Gravadora nova',
		'new_country'  => 'País novo',
		'new_artist'   => 'Artista novo',
		'new_genre'    => 'Gênero novo', // separado por ; ou ,
		'old_cover' => 'Capa atual', // com Completar = "trocar capa": nome do arquivo que será trocado
		'fill'      => 'Completar',    // "vídeos", "créditos", "descrição" ou "cadastro" (o resto): preenche o que falta num álbum que já existe
	);
}

// ============================================================
// Página no admin — item de menu principal (fora de Ferramentas)
// ============================================================
add_action( 'admin_menu', function () {
	add_menu_page(
		'Importar Álbuns',        // título da página
		'Importar Álbuns',        // texto do menu
		'manage_options',
		'bandas-importer',
		'bandas_import_render_page',
		'dashicons-upload',       // ícone (veja outros em developer.wordpress.org/resource/dashicons)
		6                          // posição no menu — ajuste se quiser mais acima/abaixo
	);
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( $hook !== 'toplevel_page_bandas-importer' ) {
		return;
	}
	wp_enqueue_script( 'jquery-ui-autocomplete' );
} );

function bandas_import_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Sem permissão.' );
	}

	// Upload do CSV (POST normal, fora do ciclo de AJAX)
	$rows_json = '';
	$parse_error = '';

	if ( isset( $_POST['bandas_import_upload'] ) && check_admin_referer( 'bandas_import_upload_action', 'bandas_import_nonce' ) ) {
		if ( empty( $_FILES['bandas_csv']['tmp_name'] ) ) {
			$parse_error = 'Nenhum arquivo enviado.';
		} else {
			$rows = bandas_import_parse_csv( $_FILES['bandas_csv']['tmp_name'] );
			if ( is_wp_error( $rows ) ) {
				$parse_error = $rows->get_error_message();
			} else {
				// guarda em transient temporária (1h) pra o AJAX consumir em lotes
				$import_id = 'bandas_import_' . wp_generate_password( 8, false );
				set_transient( $import_id, $rows, HOUR_IN_SECONDS );
				$rows_json = wp_json_encode( array(
					'import_id' => $import_id,
					'total'     => count( $rows ),
				) );
			}
		}
	}

	?>
	<div class="wrap">
		<h1>Importar Álbuns</h1>

		<h2 class="nav-tab-wrapper">
			<a href="#" class="nav-tab bandas-tab-link bandas-tab-active" data-tab="planilha">Importar planilha (CSV)</a>
			<a href="#" class="nav-tab bandas-tab-link" data-tab="individual">Cadastrar item individual</a>
		</h2>

		<div id="bandas-tab-planilha" class="bandas-tab-panel">

		<?php if ( $parse_error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $parse_error ); ?></p></div>
		<?php endif; ?>

		<?php if ( ! $rows_json ) : ?>
			<p>Envie um arquivo <strong>.csv</strong> (separado por vírgula, cabeçalho na primeira linha) com as colunas: 
			<?php echo esc_html( implode( ', ', bandas_import_column_map() ) ); ?></p>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'bandas_import_upload_action', 'bandas_import_nonce' ); ?>
				<input type="file" name="bandas_csv" accept=".csv" required>
				<p><button type="submit" name="bandas_import_upload" value="1" class="button button-primary">Carregar planilha</button></p>
			</form>
		<?php else : ?>
			<div id="bandas-import-app" data-import='<?php echo esc_attr( $rows_json ); ?>' data-nonce="<?php echo esc_attr( wp_create_nonce( 'bandas_import_batch' ) ); ?>">
				<p><strong>Total de linhas:</strong> <span id="bandas-total"></span></p>
				<progress id="bandas-progress" value="0" max="100" style="width:100%;height:24px;"></progress>
				<p id="bandas-status">Pronto para começar.</p>
				<button id="bandas-start" class="button button-primary">Iniciar importação</button>
				<h2>Log</h2>
				<table class="widefat striped">
					<thead><tr><th>Linha</th><th>Título</th><th>Status</th><th>Detalhe</th></tr></thead>
					<tbody id="bandas-log"></tbody>
				</table>
			</div>
		<?php endif; ?>

		</div><!-- /#bandas-tab-planilha -->

		<div id="bandas-tab-individual" class="bandas-tab-panel" style="display:none;">
			<p>Preencha os campos de um álbum e clique em Importar. O mesmo tratamento automático da planilha
			(busca/criação de gênero e país, download da capa pela URL, parsing da tracklist, links nulos quando vazios)
			é aplicado aqui também.</p>

			<form id="bandas-single-form" onsubmit="return false;">
				<?php wp_nonce_field( 'bandas_import_single', 'bandas_single_nonce' ); ?>
				<table class="form-table">
					<tr><th><label>Álbum (título)</label></th><td><input type="text" name="title" class="regular-text" required></td></tr>
					<tr><th><label>Artista</label></th><td><input type="text" name="artist" class="regular-text"></td></tr>
					<tr><th><label>Ano / Data</label></th><td><input type="text" name="released" class="regular-text" placeholder="1970 ou 1970-05-01"></td></tr>
					<tr><th><label>Gravadora</label></th><td><input type="text" name="label" id="bandas-import-label" class="regular-text" autocomplete="off"><p class="description">Busque uma gravadora já usada ou digite um nome novo.</p></td></tr>
					<tr><th><label>Gênero</label></th><td><input type="text" name="genre" id="bandas-import-genre" class="regular-text" placeholder="Psychedelic Rock; Rock & Roll" autocomplete="off"><p class="description">Autocomplete no último termo. Vários gêneros: use <code>;</code> (vírgulas viram <code>;</code> ao sair do campo).</p></td></tr>
					<tr><th><label>País</label></th><td><input type="text" name="country" id="bandas-import-country" class="regular-text" placeholder="Inglaterra" autocomplete="off"><p class="description">Busque um país já cadastrado ou digite um nome novo.</p></td></tr>
					<tr><th><label>Capa (URL)</label></th><td><input type="url" name="cover_url" class="regular-text" placeholder="https://..."></td></tr>
					<tr><th><label>Tracklist</label></th>
						<td>
							<textarea name="tracklist" rows="8" class="large-text" placeholder="Cole aqui direto do Discogs (nome + tab + duração), uma faixa por linha"></textarea>
						</td>
					</tr>
					<tr><th colspan="2"><h3>Links</h3></th></tr>
					<tr><th><label>Afiliado</label></th><td><input type="url" name="amazon" class="regular-text"></td></tr>
					<tr><th><label>Deezer</label></th><td><input type="url" name="deezer" class="regular-text"></td></tr>
					<tr><th><label>Last.fm</label></th><td><input type="url" name="lastfm" class="regular-text"></td></tr>
					<tr><th><label>Spotify</label></th><td><input type="url" name="spotify" class="regular-text"></td></tr>
					<tr><th><label>Youtube</label></th><td><input type="url" name="youtube" class="regular-text"></td></tr>
					<tr><th><label>Wikipedia</label></th><td><input type="url" name="wikipedia" class="regular-text"></td></tr>
				</table>
				<p>
					<button type="submit" id="bandas-single-submit" class="button button-primary">Importar este item</button>
					<span id="bandas-single-status" style="margin-left:10px;"></span>
				</p>
			</form>

			<h2>Log</h2>
			<table class="widefat striped">
				<thead><tr><th>Título</th><th>Status</th><th>Detalhe</th></tr></thead>
				<tbody id="bandas-single-log"></tbody>
			</table>
		</div><!-- /#bandas-tab-individual -->

		<style>
			.ui-autocomplete {
				z-index: 100000;
				max-height: 220px;
				overflow-y: auto;
				background: #fff;
				border: 1px solid #c3c4c7;
				box-shadow: 0 2px 6px rgba(0,0,0,.08);
				padding: 0;
				margin: 0;
				list-style: none;
			}
			.ui-autocomplete .ui-menu-item-wrapper {
				display: block;
				padding: 6px 10px;
				cursor: pointer;
			}
			.ui-autocomplete .ui-state-active,
			.ui-autocomplete .ui-menu-item-wrapper.ui-state-active {
				background: #2271b1;
				color: #fff;
			}
		</style>
		<script>
		(function () {
			var searchConfig = <?php echo wp_json_encode([
				'url' => admin_url('admin-ajax.php'),
				'label' => [
					'action' => 'bandas_search_labels',
					'nonce' => wp_create_nonce('bandas_search_labels'),
				],
				'terms' => [
					'action' => 'bandas_search_terms',
					'nonce' => wp_create_nonce('bandas_search_terms'),
				],
			]); ?>;

			// jQuery UI carrega no footer — precisa esperar ready, senão .autocomplete não existe.
			jQuery(function ($) {
				function bindMetaAutocomplete(selector, conf) {
					if (!$.fn.autocomplete) return;
					$(selector).autocomplete({
						minLength: 1,
						delay: 150,
						source: function (request, response) {
							$.getJSON(searchConfig.url, {
								action: conf.action,
								nonce: conf.nonce,
								q: request.term
							}).done(function (payload) {
								var items = (payload && payload.success && payload.data) ? payload.data : [];
								response($.map(items, function (item) {
									return { label: item.name, value: item.name };
								}));
							}).fail(function () {
								response([]);
							});
						}
					});
				}

				function bindTermAutocomplete(selector, taxonomy) {
					if (!$.fn.autocomplete) return;
					$(selector).autocomplete({
						minLength: 1,
						delay: 150,
						source: function (request, response) {
							var raw = request.term || '';
							var parts = raw.split(/[;,]/);
							var current = $.trim(parts[parts.length - 1] || '');
							if (!current) {
								response([]);
								return;
							}
							$.getJSON(searchConfig.url, {
								action: searchConfig.terms.action,
								nonce: searchConfig.terms.nonce,
								taxonomy: taxonomy,
								q: current
							}).done(function (payload) {
								var items = (payload && payload.success && payload.data) ? payload.data : [];
								response($.map(items, function (item) {
									return {
										label: item.name,
										value: item.name,
										prefix: $.trim(parts.slice(0, -1).join('; '))
									};
								}));
							}).fail(function () {
								response([]);
							});
						},
						focus: function () {
							return false;
						},
						select: function (_event, ui) {
							var prefix = ui.item.prefix ? (ui.item.prefix + '; ') : '';
							$(this).val(prefix + ui.item.value);
							return false;
						}
					});
				}

				bindMetaAutocomplete('#bandas-import-label', searchConfig.label);
				bindTermAutocomplete('#bandas-import-genre', 'genre');
				bindTermAutocomplete('#bandas-import-country', 'country');

				$('#bandas-import-genre').on('blur', function () {
					var val = String($(this).val() || '');
					if (val.indexOf(',') === -1) return;
					var next = val
						.split(/[,;]+/)
						.map(function (part) {
							return $.trim(part);
						})
						.filter(Boolean)
						.join('; ');
					$(this).val(next);
				});
			});

			document.querySelectorAll('.bandas-tab-link').forEach(function (link) {
				link.addEventListener('click', function (e) {
					e.preventDefault();
					document.querySelectorAll('.bandas-tab-link').forEach(l => l.classList.remove('bandas-tab-active', 'nav-tab-active'));
					this.classList.add('bandas-tab-active', 'nav-tab-active');
					document.querySelectorAll('.bandas-tab-panel').forEach(p => p.style.display = 'none');
					document.getElementById('bandas-tab-' + this.dataset.tab).style.display = '';
				});
			});

			// --- aba: importar planilha (lote com barra de progresso) ---
			const app = document.getElementById('bandas-import-app');
			if (app) {
				const data = JSON.parse(app.dataset.import);
				const nonce = app.dataset.nonce;
				const batchSize = <?php echo (int) BANDAS_IMPORT_BATCH_SIZE; ?>;
				let offset = 0;

				document.getElementById('bandas-total').textContent = data.total;

				document.getElementById('bandas-start').addEventListener('click', function () {
					this.disabled = true;
					offset = 0;
					document.getElementById('bandas-log').innerHTML = '';
					runBatch();
				});

				function runBatch() {
					const status = document.getElementById('bandas-status');
					status.textContent = 'Processando linhas ' + offset + ' a ' + Math.min(offset + batchSize, data.total) + '...';

					const form = new FormData();
					form.append('action', 'bandas_import_batch');
					form.append('nonce', nonce);
					form.append('import_id', data.import_id);
					form.append('offset', offset);
					form.append('batch_size', batchSize);

					fetch(ajaxurl, { method: 'POST', body: form })
						.then(r => r.json())
						.then(res => {
							if (!res.success) {
								status.textContent = 'Erro: ' + (res.data || 'desconhecido');
								document.getElementById('bandas-start').disabled = false;
								return;
							}
							const body = res.data;
							body.log.forEach(function (item) {
								const tr = document.createElement('tr');
								tr.innerHTML = '<td>' + item.linha + '</td><td>' + item.titulo + '</td><td>' + item.status + '</td><td>' + item.detalhe + '</td>';
								document.getElementById('bandas-log').appendChild(tr);
							});

							offset += batchSize;
							const pct = Math.min(100, Math.round((offset / data.total) * 100));
							document.getElementById('bandas-progress').value = pct;

							if (offset < data.total) {
								runBatch();
							} else {
								status.textContent = 'Importação concluída!';
								document.getElementById('bandas-start').disabled = false;
							}
						})
						.catch(err => {
							status.textContent = 'Erro de rede: ' + err;
							document.getElementById('bandas-start').disabled = false;
						});
				}
			}

			// --- aba: cadastro individual ---
			const singleForm = document.getElementById('bandas-single-form');
			if (singleForm) {
				singleForm.addEventListener('submit', function () {
					const status = document.getElementById('bandas-single-status');
					const submitBtn = document.getElementById('bandas-single-submit');
					submitBtn.disabled = true;
					status.textContent = 'Importando...';

					const form = new FormData(singleForm);
					form.append('action', 'bandas_import_single');

					fetch(ajaxurl, { method: 'POST', body: form })
						.then(r => r.json())
						.then(res => {
							submitBtn.disabled = false;

							// resposta "-1" ou "0" (texto puro do wp_die) indica nonce
							// expirado/sessão caída — não é um erro de validação normal
							if (res === -1 || res === 0 || typeof res !== 'object' || res === null) {
								status.textContent = 'Sessão expirada — recarregue a página e tente de novo.';
								return;
							}
							if (!res.success) {
								status.textContent = 'Erro: ' + (res.data || 'desconhecido');
								return;
							}
							const item = res.data;
							status.textContent = item.status === 'criado' ? 'Criado com sucesso!' : item.status === 'atualizado' ? 'Atualizado!' : (item.status === 'pulado' ? 'Já existia, pulado.' : 'Erro.');
							const tr = document.createElement('tr');
							tr.innerHTML = '<td>' + item.titulo + '</td><td>' + item.status + '</td><td>' + item.detalhe + '</td>';
							document.getElementById('bandas-single-log').prepend(tr);
							if (item.status === 'criado') {
								singleForm.reset();
							}
						})
						.catch(err => {
							submitBtn.disabled = false;
							status.textContent = 'Erro de rede: ' + err;
						});
				});
			}
		})();
		</script>
	<?php
}

// ============================================================
// Parser do CSV
// ============================================================
function bandas_import_parse_csv( $tmp_path ) {
	$handle = fopen( $tmp_path, 'r' );
	if ( ! $handle ) {
		return new WP_Error( 'file', 'Não consegui abrir o arquivo enviado.' );
	}
	// Sem caractere de escape: as listas em JSON têm \" dentro, e o padrão do PHP as quebra.
	$header = fgetcsv( $handle, null, ',', '"', '' );
	if ( ! $header ) {
		fclose( $handle );
		return new WP_Error( 'empty', 'Planilha vazia ou inválida.' );
	}
	// Marcador invisível (BOM) que Excel e afins põem no começo do arquivo.
	$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );
	$header = array_map( 'trim', $header );
	$title  = bandas_import_column_map()['title'];
	if ( ! in_array( $title, $header, true ) ) {
		fclose( $handle );
		return new WP_Error( 'header', 'Não achei a coluna "' . $title . '" na primeira linha. Nada foi importado.' );
	}
	$rows = array();
	while ( ( $line = fgetcsv( $handle, null, ',', '"', '' ) ) !== false ) {
		if ( count( $line ) === 1 && trim( $line[0] ) === '' ) {
			continue; // linha em branco
		}
		$row = array();
		foreach ( $header as $i => $col ) {
			$row[ $col ] = isset( $line[ $i ] ) ? trim( $line[ $i ] ) : '';
		}
		$rows[] = $row;
	}
	fclose( $handle );
	return $rows;
}

// ============================================================
// AJAX: processa um lote de linhas (aba "Importar planilha")
// ============================================================
add_action( 'wp_ajax_bandas_import_batch', function () {
	check_ajax_referer( 'bandas_import_batch', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Sem permissão.', 403 );
	}

	$import_id  = sanitize_text_field( $_POST['import_id'] ?? '' );
	$offset     = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
	$batch_size = max( 1, (int) ( $_POST['batch_size'] ?? BANDAS_IMPORT_BATCH_SIZE ) );

	$rows = get_transient( $import_id );
	if ( ! is_array( $rows ) ) {
		wp_send_json_error( 'Importação expirada ou inválida. Suba a planilha de novo.' );
	}

	$slice = array_slice( $rows, $offset, $batch_size, true );
	$log = array();

	bandas_import_load_media_includes();

	foreach ( $slice as $i => $row ) {
		$linha = $i + 2; // $i já é o índice absoluto; +2 compensa cabeçalho e index 0
		$log[] = bandas_import_process_row( $linha, $row );
	}

	// se acabou, limpa a transient
	if ( $offset + $batch_size >= count( $rows ) ) {
		delete_transient( $import_id );
	}

	wp_send_json_success( array( 'log' => $log ) );
} );

/**
 * Carrega os includes do wp-admin necessários pra media_sideload_image().
 * Compartilhado pelos dois handlers AJAX (lote e individual).
 */
function bandas_import_load_media_includes() {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
}

// ============================================================
// AJAX: cadastra um único álbum (aba "Cadastrar item individual")
// ============================================================
add_action( 'wp_ajax_bandas_import_single', function () {
	check_ajax_referer( 'bandas_import_single', 'bandas_single_nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Sem permissão.', 403 );
	}

	$map = bandas_import_column_map();

	// campos de texto curto (título, artista, ano, gravadora, gênero, país)
	$text_fields = array( 'title', 'artist', 'released', 'label', 'genre', 'country' );
	// campos de URL (capa + os 6 links)
	$url_fields = array( 'cover_url', 'amazon', 'deezer', 'lastfm', 'spotify', 'youtube', 'wikipedia' );

	$row = array();

	foreach ( $text_fields as $key ) {
		$val = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$row[ $map[ $key ] ] = $val;
	}

	foreach ( $url_fields as $key ) {
		$val = isset( $_POST[ $key ] ) ? esc_url_raw( wp_unslash( $_POST[ $key ] ) ) : '';
		$row[ $map[ $key ] ] = $val;
	}

	// tracklist é o único campo multi-linha — usa wp_strip_all_tags (preservando quebras de
	// linha e tabs) em vez de sanitize_text_field (que removeria as quebras/tabs do Discogs)
	$tracklist_raw = isset( $_POST['tracklist'] ) ? wp_unslash( $_POST['tracklist'] ) : '';
	$row[ $map['tracklist'] ] = wp_strip_all_tags( $tracklist_raw, false );

	if ( '' === trim( $row[ $map['title'] ] ) ) {
		wp_send_json_error( 'O título do álbum é obrigatório.' );
	}

	bandas_import_load_media_includes();

	$result = bandas_import_process_row( 'manual', $row );

	wp_send_json_success( $result );
} );

/**
 * Lê um campo do $row de forma segura: se a coluna não estiver mapeada em
 * $map ou não existir na planilha, retorna string vazia em vez de warning.
 */
function bandas_import_field( $row, $map, $key ) {
	$col = $map[ $key ] ?? null;
	if ( ! $col || ! isset( $row[ $col ] ) ) {
		return '';
	}
	return trim( (string) $row[ $col ] );
}

/**
 * Álbum já cadastrado com o mesmo título E artista. Só o título não basta:
 * bandas diferentes têm discos homônimos.
 */
// O ano só desempata quando há mais de um álbum com o mesmo título e artista.
function bandas_import_find_existing( $title, $artist, $released = '' ) {
	global $wpdb;

	$normalize = function ( $text ) {
		return strtolower( remove_accents( trim( api_decode_text( $text ) ) ) );
	};

	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts}
		 WHERE post_type = %s
		   AND post_status IN ('publish', 'draft', 'pending', 'future', 'private')
		   AND post_title IN (%s, %s)
		 ORDER BY ID ASC",
		BANDAS_IMPORT_POST_TYPE,
		$title,
		esc_html( $title )
	) );

	$artist = $normalize( $artist );
	$year = api_released_to_year( bandas_import_parse_released( $released ) );
	$first = null;
	foreach ( $ids as $id ) {
		$other = $normalize( get_post_meta( $id, 'artist', true ) );
		// sem artista de um dos lados não dá pra distinguir: trata como duplicado
		if ( '' === $artist || '' === $other || $artist === $other ) {
			if ( ! $year || $year === api_released_to_year( get_post_meta( $id, 'released', true ) ) ) {
				return get_post( $id );
			}
			$first = $first ?? $id;
		}
	}

	return $first ? get_post( $first ) : null;
}

function bandas_import_process_row( $linha, $row ) {
	$map = bandas_import_column_map();
	$title = bandas_import_field( $row, $map, 'title' );

	if ( '' === $title ) {
		return array( 'linha' => $linha, 'titulo' => '', 'status' => 'erro', 'detalhe' => 'sem título' );
	}

	// evita duplicar
	$existing = bandas_import_find_existing( $title, bandas_import_field( $row, $map, 'artist' ), bandas_import_field( $row, $map, 'released' ) );
	$fillers = array(
		'vídeos'   => 'bandas_import_fill_videos',
		'créditos' => 'bandas_import_fill_credits',
		'corrigir créditos' => 'bandas_import_replace_credits',
		'descrição' => 'bandas_import_fill_descriptions',
		'corrigir descrição' => 'bandas_import_replace_description',
		'cadastro' => 'bandas_import_fill_album',
		'corrigir cadastro' => 'bandas_import_correct_album',
		'trocar vídeo' => 'bandas_import_replace_video',
		'trocar capa' => 'bandas_import_replace_cover',
		'trocar faixas' => 'bandas_import_replace_tracks',
	);
	$filler = $fillers[ mb_strtolower( bandas_import_field( $row, $map, 'fill' ) ) ] ?? null;
	if ( $existing && $filler ) {
		return $filler( $linha, $existing, $row, $map );
	}
	if ( $existing ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'pulado', 'detalhe' => 'já existe (post ' . $existing->ID . ', ' . $existing->post_status . ')' );
	}
	if ( $filler ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'pulado', 'detalhe' => 'álbum não cadastrado; nada a completar' );
	}

	// Nasce como rascunho e só é publicado no fim: publicar antes das metas dispara
	// a revalidação do front com o álbum ainda vazio.
	$post_id = wp_insert_post( array(
		'post_type'   => BANDAS_IMPORT_POST_TYPE,
		'post_title'  => wp_slash( $title ),
		'post_status' => 'draft',
	), true );

	if ( is_wp_error( $post_id ) ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'erro', 'detalhe' => $post_id->get_error_message() );
	}

	update_post_meta( $post_id, 'artist', bandas_import_field( $row, $map, 'artist' ) );
	update_post_meta( $post_id, 'label', bandas_import_field( $row, $map, 'label' ) );
	update_post_meta( $post_id, 'released', bandas_import_parse_released( bandas_import_field( $row, $map, 'released' ) ) );
	api_sync_released_year( $post_id );
	api_update_json_meta( $post_id, 'tracklist', bandas_import_parse_tracklist( bandas_import_field( $row, $map, 'tracklist' ) ) );
	api_update_json_meta( $post_id, 'links', bandas_import_build_links( $row, $map ) );

	// taxonomias — busca o termo pelo nome; se não existir, cria
	$genre_names = bandas_import_split_multi( bandas_import_field( $row, $map, 'genre' ) );
	if ( $genre_names ) {
		$genre_ids = array();
		foreach ( $genre_names as $name ) {
			$genre_ids[] = bandas_import_get_or_create_term( $name, 'genre' );
		}
		wp_set_object_terms( $post_id, array_filter( $genre_ids ), 'genre' );
	}
	$country_names = bandas_import_split_multi( bandas_import_field( $row, $map, 'country' ) );
	if ( $country_names ) {
		$country_ids = array();
		foreach ( $country_names as $name ) {
			$country_ids[] = bandas_import_get_or_create_term( $name, 'country' );
		}
		wp_set_object_terms( $post_id, array_filter( $country_ids ), 'country' );
	}

	// capa
	$cover_url = bandas_import_field( $row, $map, 'cover_url' );
	$detalhe = 'post ' . $post_id;
	if ( $cover_url ) {
		$attachment_id = bandas_import_sideload_cover( $cover_url, $post_id, $title );
		if ( is_wp_error( $attachment_id ) ) {
			// sem a capa, fica como rascunho para revisão
			$detalhe .= ' (mantido como rascunho; capa falhou: ' . esc_html( $attachment_id->get_error_message() ) . ')';
			return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'criado', 'detalhe' => $detalhe );
		}
		update_post_meta( $post_id, 'cover', $attachment_id );
	}

	if ( 'rascunho' === mb_strtolower( bandas_import_field( $row, $map, 'status' ) ) ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'criado', 'detalhe' => $detalhe . ' (rascunho, como pedido na planilha)' );
	}

	$published = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ), true );
	if ( is_wp_error( $published ) ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'erro', 'detalhe' => $detalhe . ' (ficou como rascunho: ' . esc_html( $published->get_error_message() ) . ')' );
	}

	return array( 'linha' => $linha, 'titulo' => esc_html( $title ), 'status' => 'criado', 'detalhe' => $detalhe );
}

/**
 * Preenche os vídeos que faltam num álbum já cadastrado. Nunca troca um vídeo
 * existente nem mexe em outro campo; as faixas são casadas pelo nome.
 */
function bandas_import_fill_videos( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );

	$links = json_decode( (string) get_post_meta( $post->ID, 'links', true ), true );
	$links = is_array( $links ) ? $links : array();
	$album_video = esc_url_raw( bandas_import_field( $row, $map, 'youtube' ) );
	$album_filled = $album_video && empty( $links['youtube'] );
	if ( $album_filled ) {
		$links['youtube'] = $album_video;
		api_update_json_meta( $post->ID, 'links', $links );
	}

	$videos = array();
	$new_tracks = json_decode( bandas_import_field( $row, $map, 'tracklist' ), true );
	foreach ( api_normalize_album_tracklist( is_array( $new_tracks ) ? $new_tracks : array() ) as $track ) {
		if ( $track['youtube_id'] ) {
			$videos[ sanitize_title( $track['name'] ) ] = $track;
		}
	}

	// Com vídeo ou playlist do disco, faixas avulsas atrapalham: o player tocaria só elas.
	if ( ! empty( $links['youtube'] ) ) {
		$videos = array();
	}

	$tracks = api_normalize_album_tracklist( get_post_meta( $post->ID, 'tracklist', true ) );
	$filled = 0;
	foreach ( $tracks as $i => $track ) {
		$video = $videos[ sanitize_title( $track['name'] ) ] ?? null;
		if ( $video && ! $track['youtube_url'] ) {
			$tracks[ $i ]['youtube_url'] = $video['youtube_url'];
			$tracks[ $i ]['youtube_id']  = $video['youtube_id'];
			$filled++;
		}
	}
	if ( $filled ) {
		api_update_json_meta( $post->ID, 'tracklist', $tracks );
	}

	if ( ! $album_filled && ! $filled ) {
		return $result + array( 'detalhe' => 'nenhum vídeo faltando (post ' . $post->ID . ')' );
	}

	bandas_request_frontend_revalidate( $post->ID );
	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': ' . ( $album_filled ? 'vídeo do álbum, ' : '' ) . $filled . ' faixa(s) com vídeo' );
}

/**
 * Completa o cadastro de um álbum que já existe: só os campos vazios. Com a
 * situação "publicar", publica o rascunho que ficar completo.
 */
function bandas_import_fill_album( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$id = $post->ID;
	$filled = array();

	$label = bandas_import_field( $row, $map, 'label' );
	if ( $label && '' === trim( (string) get_post_meta( $id, 'label', true ) ) ) {
		update_post_meta( $id, 'label', $label );
		$filled[] = 'gravadora';
	}

	$released = bandas_import_parse_released( bandas_import_field( $row, $map, 'released' ) );
	if ( $released && ! get_post_meta( $id, 'released', true ) ) {
		update_post_meta( $id, 'released', $released );
		api_sync_released_year( $id );
		$filled[] = 'ano';
	}

	foreach ( array( 'genre' => 'gênero', 'country' => 'país' ) as $taxonomy => $name ) {
		$terms = bandas_import_split_multi( bandas_import_field( $row, $map, $taxonomy ) );
		if ( $terms && ! get_the_terms( $id, $taxonomy ) ) {
			$term_ids = array();
			foreach ( $terms as $term ) {
				$term_ids[] = bandas_import_get_or_create_term( $term, $taxonomy );
			}
			wp_set_object_terms( $id, array_filter( $term_ids ), $taxonomy );
			$filled[] = $name;
		}
	}

	$tracks = json_decode( bandas_import_parse_tracklist( bandas_import_field( $row, $map, 'tracklist' ) ), true );
	if ( $tracks && ! api_normalize_album_tracklist( get_post_meta( $id, 'tracklist', true ) ) ) {
		api_update_json_meta( $id, 'tracklist', $tracks );
		$filled[] = 'faixas';
	}

	$links = json_decode( (string) get_post_meta( $id, 'links', true ), true );
	$links = is_array( $links ) ? $links : array();
	// Pedaços de planilha que viraram "link" contam como vazios.
	$valid_links = array_filter( $links, fn( $link ) => ! $link || preg_match( '#^https?://#i', (string) $link ) );
	if ( count( $valid_links ) < count( $links ) ) {
		$links = $valid_links;
		api_update_json_meta( $id, 'links', $links );
		$filled[] = 'links inválidos removidos';
	}
	$new_links = array_filter( json_decode( bandas_import_build_links( $row, $map ), true ) );
	$missing_links = array_diff_key( $new_links, array_filter( $links ) );
	if ( $missing_links ) {
		api_update_json_meta( $id, 'links', array_merge( $links, array_map( 'esc_url_raw', $missing_links ) ) );
		$filled[] = 'links (' . implode( ', ', array_keys( $missing_links ) ) . ')';
	}

	$cover_url = bandas_import_field( $row, $map, 'cover_url' );
	if ( $cover_url && ! get_post_meta( $id, 'cover', true ) ) {
		$attachment_id = bandas_import_sideload_cover( $cover_url, $id, $post->post_title );
		if ( is_wp_error( $attachment_id ) ) {
			$result['status'] = 'erro';
			return $result + array( 'detalhe' => 'post ' . $id . ': capa falhou: ' . esc_html( $attachment_id->get_error_message() ) );
		}
		update_post_meta( $id, 'cover', $attachment_id );
		$filled[] = 'capa';
	}

	// Os créditos já atualizam a própria página; aqui só interessa saber se entraram.
	if ( bandas_import_field( $row, $map, 'credits' ) ) {
		$credits = bandas_import_fill_credits( $linha, $post, $row, $map );
		if ( 'atualizado' === $credits['status'] ) {
			$filled[] = 'créditos';
		}
	}

	$detail = 'post ' . $id . ': ' . ( $filled ? 'preenchido: ' . implode( ', ', $filled ) : 'nada faltando' );

	if ( 'publicar' === mb_strtolower( bandas_import_field( $row, $map, 'status' ) ) && 'publish' !== $post->post_status ) {
		$missing = bandas_import_missing_fields( $id );
		if ( $missing ) {
			$detail .= '; continua rascunho, falta: ' . implode( ', ', $missing );
		} else {
			$published = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );
			if ( is_wp_error( $published ) ) {
				$result['status'] = 'erro';
				return $result + array( 'detalhe' => $detail . '; não publicou: ' . esc_html( $published->get_error_message() ) );
			}
			$result['status'] = 'atualizado';
			return $result + array( 'detalhe' => $detail . '; publicado' );
		}
	} elseif ( $filled ) {
		bandas_request_frontend_revalidate( $id );
	}

	if ( $filled ) {
		$result['status'] = 'atualizado';
	}
	return $result + array( 'detalhe' => $detail );
}

/**
 * Corrige título, artista, ano, gravadora, país e gêneros. Cada campo só muda se o do cadastro
 * ainda for o valor atual informado na planilha. O endereço do álbum não muda.
 */
function bandas_import_correct_album( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$id     = $post->ID;
	$fixed  = array();
	$paths  = bandas_album_revalidate_paths( $id ); // as listas de onde o álbum sai também mudam

	$year = api_released_to_year( bandas_import_field( $row, $map, 'released' ) );
	$released = bandas_import_parse_released( bandas_import_field( $row, $map, 'new_released' ) );
	if ( $year && api_released_to_year( $released ) && $year === api_released_to_year( get_post_meta( $id, 'released', true ) ) ) {
		update_post_meta( $id, 'released', $released );
		api_sync_released_year( $id );
		$fixed[] = 'ano';
	}

	$label = bandas_import_field( $row, $map, 'new_label' );
	if ( $label && bandas_import_field( $row, $map, 'label' ) === trim( (string) get_post_meta( $id, 'label', true ) ) ) {
		update_post_meta( $id, 'label', wp_slash( $label ) );
		$fixed[] = 'gravadora';
	}

	$country = bandas_import_field( $row, $map, 'new_country' );
	$terms   = get_the_terms( $id, 'country' );
	$current = $terms && ! is_wp_error( $terms ) ? wp_list_pluck( $terms, 'name' ) : array();
	if ( $country && array( bandas_import_field( $row, $map, 'country' ) ) === $current ) {
		$term_id = bandas_import_get_or_create_term( $country, 'country' );
		if ( $term_id && ! is_wp_error( wp_set_object_terms( $id, array( $term_id ), 'country' ) ) ) {
			$fixed[] = 'país';
		}
	}

	$genres  = bandas_import_split_multi( bandas_import_field( $row, $map, 'new_genre' ) );
	$old     = bandas_import_split_multi( bandas_import_field( $row, $map, 'genre' ) );
	$terms   = get_the_terms( $id, 'genre' );
	$current = $terms && ! is_wp_error( $terms ) ? wp_list_pluck( $terms, 'name' ) : array();
	$lower   = fn( $names ) => array_map( fn( $name ) => mb_strtolower( api_decode_text( $name ) ), $names );
	if ( $genres && count( $old ) === count( $current ) && ! array_diff( $lower( $old ), $lower( $current ) ) ) {
		$term_ids = array_filter( array_map( fn( $name ) => bandas_import_get_or_create_term( $name, 'genre' ), $genres ) );
		if ( $term_ids && ! is_wp_error( wp_set_object_terms( $id, $term_ids, 'genre' ) ) ) {
			$fixed[] = 'gêneros';
		}
	}

	// O álbum foi achado pelo título e pelo artista da planilha, então os atuais já conferem.
	$artist = bandas_import_field( $row, $map, 'new_artist' );
	if ( $artist && '' !== bandas_import_field( $row, $map, 'artist' ) && $artist !== api_decode_text( get_post_meta( $id, 'artist', true ) ) ) {
		update_post_meta( $id, 'artist', wp_slash( $artist ) );
		$fixed[] = 'artista';
	}

	$title = bandas_import_field( $row, $map, 'new_title' );
	if ( $title && $title !== api_decode_text( $post->post_title ) ) {
		$updated = wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( $title ) ), true );
		if ( is_wp_error( $updated ) ) {
			$result['status'] = 'erro';
			return $result + array( 'detalhe' => 'post ' . $id . ': ' . esc_html( $updated->get_error_message() ) );
		}
		$fixed[] = 'título';
	}

	if ( ! $fixed ) {
		return $result + array( 'detalhe' => 'o cadastro já é outro (post ' . $id . ')' );
	}
	bandas_request_frontend_revalidate( $id, array_values( array_unique( array_merge( $paths, bandas_album_revalidate_paths( $id ) ) ) ) );
	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $id . ': corrigido: ' . implode( ', ', $fixed ) );
}

/**
 * Troca um vídeo de álbum que saiu do ar. Se o link do cadastro já não for o
 * informado na planilha, alguém corrigiu antes: não mexe.
 */
function bandas_import_replace_video( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );

	$links = json_decode( (string) get_post_meta( $post->ID, 'links', true ), true );
	$current = is_array( $links ) ? trim( (string) ( $links['youtube'] ?? '' ) ) : '';
	$video = esc_url_raw( bandas_import_field( $row, $map, 'youtube' ) );

	// "remover" tira o vídeo do álbum, para o player usar os vídeos de cada faixa.
	$remove = 'remover' === strtolower( bandas_import_field( $row, $map, 'youtube' ) );

	if ( ! $video || '' === $current || $current !== bandas_import_field( $row, $map, 'old_video' ) ) {
		return $result + array( 'detalhe' => 'o vídeo do cadastro já é outro (post ' . $post->ID . ')' );
	}

	$links['youtube'] = $remove ? null : $video;
	api_update_json_meta( $post->ID, 'links', $links );
	bandas_request_frontend_revalidate( $post->ID, array( '/album/' . $post->post_name ) );

	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ( $remove ? ': vídeo do álbum removido' : ': vídeo trocado' ) );
}

/** Troca a capa só se o arquivo do cadastro ainda for o informado. A antiga continua na biblioteca. */
function bandas_import_replace_cover( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$file   = basename( (string) get_attached_file( absint( get_post_meta( $post->ID, 'cover', true ) ) ) );
	$url    = bandas_import_field( $row, $map, 'cover_url' );

	if ( ! $url || '' === $file || $file !== bandas_import_field( $row, $map, 'old_cover' ) ) {
		return $result + array( 'detalhe' => 'a capa do cadastro já é outra (post ' . $post->ID . ')' );
	}

	$attachment_id = bandas_import_sideload_cover( $url, $post->ID, $post->post_title );
	if ( is_wp_error( $attachment_id ) ) {
		$result['status'] = 'erro';
		return $result + array( 'detalhe' => 'post ' . $post->ID . ': capa falhou: ' . esc_html( $attachment_id->get_error_message() ) );
	}
	update_post_meta( $post->ID, 'cover', $attachment_id );
	bandas_request_frontend_revalidate( $post->ID );

	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': capa trocada' );
}

/** Troca a lista de faixas só se os nomes no cadastro ainda forem os que foram revisados. */
function bandas_import_replace_tracks( $linha, $post, $row, $map ) {
	$result  = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$current = api_normalize_album_tracklist( get_post_meta( $post->ID, 'tracklist', true ) );
	$tracks  = json_decode( bandas_import_parse_tracklist( bandas_import_field( $row, $map, 'tracklist' ) ), true );
	$names   = implode( '', array_column( $current, 'name' ) );

	if ( ! $tracks || '' === $names || bandas_import_text_signature( $names ) !== bandas_import_field( $row, $map, 'old_text' ) ) {
		return $result + array( 'detalhe' => 'as faixas do cadastro já são outras (post ' . $post->ID . ')' );
	}

	api_update_json_meta( $post->ID, 'tracklist', $tracks );
	bandas_request_frontend_revalidate( $post->ID, array( '/album/' . $post->post_name ) );

	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': ' . count( $tracks ) . ' faixas no lugar das ' . count( $current ) . ' anteriores' );
}

/** O que falta para um álbum poder ir ao ar. */
function bandas_import_missing_fields( $id ) {
	return array_keys( array_filter( array(
		'artista' => ! get_post_meta( $id, 'artist', true ),
		'ano'     => ! get_post_meta( $id, 'released', true ),
		'capa'    => ! get_post_meta( $id, 'cover', true ),
		'gênero'  => ! get_the_terms( $id, 'genre' ),
		'país'    => ! get_the_terms( $id, 'country' ),
		'faixas'  => ! api_normalize_album_tracklist( get_post_meta( $id, 'tracklist', true ) ),
	) ) );
}

/**
 * Preenche os créditos de um álbum que ainda não tem nenhum.
 */
function bandas_import_fill_credits( $linha, $post, $row, $map, $replace = false ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );

	$current = json_decode( (string) get_post_meta( $post->ID, 'credits', true ), true );
	if ( ! empty( $current ) && ! $replace ) {
		return $result + array( 'detalhe' => 'já tem créditos (post ' . $post->ID . ')' );
	}

	$items = json_decode( bandas_import_field( $row, $map, 'credits' ), true );
	$credits = array();
	foreach ( is_array( $items ) ? $items : array() as $item ) {
		$person = api_find_or_create_person( $item['name'] ?? '', absint( $item['discogs'] ?? 0 ) );
		$credit = $person ? api_normalize_album_credit( array( 'person_id' => $person->ID ) + $item ) : null;
		if ( $credit ) {
			$credits[] = $credit;
		}
	}
	if ( ! $credits ) {
		$result['status'] = 'erro';
		return $result + array( 'detalhe' => 'créditos vazios ou inválidos (post ' . $post->ID . ')' );
	}

	api_update_json_meta( $post->ID, 'credits', $credits );
	api_sync_credit_person_ids( $post->ID );

	// Só a página do álbum: as das pessoas nascem na primeira visita.
	bandas_request_frontend_revalidate( $post->ID, array( '/album/' . $post->post_name ) );
	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': ' . count( $credits ) . ' crédito(s)' );
}

/** Troca os créditos só se os do cadastro ainda forem os que foram revisados. */
function bandas_import_replace_credits( $linha, $post, $row, $map ) {
	$names = '';
	foreach ( api_normalize_album_credits( get_post_meta( $post->ID, 'credits', true ) ) as $credit ) {
		$person = get_post( absint( $credit['person_id'] ?? 0 ) );
		$names .= $person ? $person->post_title : '';
	}
	if ( '' === $names || bandas_import_text_signature( $names ) !== bandas_import_field( $row, $map, 'old_text' ) ) {
		return array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado', 'detalhe' => 'os créditos do cadastro já são outros (post ' . $post->ID . ')' );
	}
	return bandas_import_fill_credits( $linha, $post, $row, $map, true );
}

/**
 * Preenche o texto do álbum, em cada idioma, só onde ainda não há nenhum.
 */
function bandas_import_fill_descriptions( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$filled = array();

	// Antes do português: salvar o post já atualiza a página no site.
	foreach ( array_keys( BANDAS_DESCRIPTION_LANGS ) as $lang ) {
		$key  = 'description_' . $lang;
		$text = wp_kses_post( bandas_import_field( $row, $map, $key ) );
		$current = (string) get_post_meta( $post->ID, $key, true ) . api_album_bundled_description( $post->post_name, $lang );
		if ( '' !== $text && '' === trim( $current ) ) {
			update_post_meta( $post->ID, $key, wp_slash( $text ) );
			$filled[] = $lang;
		}
	}

	$text = wp_kses_post( bandas_import_field( $row, $map, 'description' ) );
	if ( '' !== $text && '' === trim( wp_strip_all_tags( $post->post_content ) ) ) {
		$updated = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $text ) ), true );
		if ( is_wp_error( $updated ) ) {
			$result['status'] = 'erro';
			return $result + array( 'detalhe' => 'post ' . $post->ID . ': ' . esc_html( $updated->get_error_message() ) );
		}
		array_unshift( $filled, 'pt' );
	} elseif ( $filled ) {
		bandas_request_frontend_revalidate( $post->ID, array( '/album/' . $post->post_name ) );
	}

	if ( ! $filled ) {
		return $result + array( 'detalhe' => 'já tem descrição (post ' . $post->ID . ')' );
	}
	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': descrição em ' . implode( ', ', $filled ) );
}

/** Assinatura de um texto: só as letras e os números, sem formatação, espaços nem aspas. */
function bandas_import_text_signature( $text ) {
	$plain = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return md5( preg_replace( '/[^\p{L}\p{N}]+/u', '', $plain ) );
}

/**
 * Troca o texto em português por uma versão corrigida, e os de outros idiomas
 * que vierem na linha. Se o português do cadastro já não for o que foi
 * revisado, alguém o editou depois: não mexe em nenhum.
 */
function bandas_import_replace_description( $linha, $post, $row, $map ) {
	$result = array( 'linha' => $linha, 'titulo' => esc_html( $post->post_title ), 'status' => 'pulado' );
	$text   = wp_kses_post( bandas_import_field( $row, $map, 'description' ) );

	if ( '' === $text || bandas_import_text_signature( $post->post_content ) !== bandas_import_field( $row, $map, 'old_text' ) ) {
		return $result + array( 'detalhe' => 'o texto do cadastro já é outro (post ' . $post->ID . ')' );
	}

	// Antes do português: salvar o post já atualiza a página no site.
	foreach ( array_keys( BANDAS_DESCRIPTION_LANGS ) as $lang ) {
		$translation = wp_kses_post( bandas_import_field( $row, $map, 'description_' . $lang ) );
		if ( '' !== $translation ) {
			update_post_meta( $post->ID, 'description_' . $lang, wp_slash( $translation ) );
		}
	}

	$updated = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $text ) ), true );
	if ( is_wp_error( $updated ) ) {
		$result['status'] = 'erro';
		return $result + array( 'detalhe' => 'post ' . $post->ID . ': ' . esc_html( $updated->get_error_message() ) );
	}
	$result['status'] = 'atualizado';
	return $result + array( 'detalhe' => 'post ' . $post->ID . ': descrição corrigida' );
}

/**
 * Baixa a capa para a biblioteca de mídia. O media_sideload_image() recusa
 * endereços sem extensão (ex.: i.scdn.co, do Spotify), então nesses casos o
 * tipo é lido do próprio arquivo.
 *
 * @return int|WP_Error
 */
function bandas_import_sideload_cover( $url, $post_id, $title ) {
	if ( preg_match( '/\.(jpe?g|png|gif|webp)(\?|$)/i', $url ) ) {
		return media_sideload_image( $url, $post_id, $title, 'id' );
	}

	$tmp = download_url( $url, 30 );
	if ( is_wp_error( $tmp ) ) {
		return $tmp;
	}

	$extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
	$mime = wp_get_image_mime( $tmp );
	if ( ! isset( $extensions[ $mime ] ) ) {
		wp_delete_file( $tmp );
		return new WP_Error( 'cover', 'O endereço da capa não é uma imagem.' );
	}

	$file = array(
		'name'     => ( sanitize_title( $title ) ?: 'capa' ) . '.' . $extensions[ $mime ],
		'tmp_name' => $tmp,
	);
	$attachment_id = media_handle_sideload( $file, $post_id, $title );
	if ( is_wp_error( $attachment_id ) ) {
		wp_delete_file( $tmp );
	}
	return $attachment_id;
}

/**
 * Busca um termo pelo nome (case-insensitive) numa taxonomia; se não existir, cria.
 * Retorna o term_id, ou false se não conseguir nem achar nem criar.
 */
function bandas_import_get_or_create_term( $name, $taxonomy ) {
	$name = trim( $name );
	if ( '' === $name ) {
		return false;
	}
	if ( 'genre' === $taxonomy ) {
		// nome antigo de um gênero que foi unido a outro
		$name = api_genre_aliases()[ sanitize_title( $name ) ] ?? $name;
	}

	// busca exata pelo nome
	$term = get_term_by( 'name', $name, $taxonomy );
	if ( $term && ! is_wp_error( $term ) ) {
		return (int) $term->term_id;
	}

	// fallback: busca case-insensitive (get_term_by é case-sensitive dependendo do collation)
	$existing = get_terms( array(
		'taxonomy'   => $taxonomy,
		'hide_empty' => false,
		'name__like' => $name,
	) );
	if ( ! is_wp_error( $existing ) ) {
		foreach ( $existing as $t ) {
			if ( 0 === strcasecmp( $t->name, $name ) ) {
				return (int) $t->term_id;
			}
		}
	}

	// não achou — cria
	$inserted = wp_insert_term( $name, $taxonomy );
	if ( is_wp_error( $inserted ) ) {
		// se o erro for "termo já existe" (corrida entre requisições), reaproveita o ID informado
		if ( isset( $inserted->error_data['term_exists'] ) ) {
			return (int) $inserted->error_data['term_exists'];
		}
		return false;
	}

	return (int) $inserted['term_id'];
}

function bandas_import_split_multi( $raw ) {
	if ( '' === trim( (string) $raw ) ) {
		return array();
	}
	$parts = preg_split( '/[;,]/', $raw );
	return array_values( array_filter( array_map( 'trim', $parts ) ) );
}

function bandas_import_parse_released( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}
	if ( preg_match( '/^\d{4}$/', $raw ) ) {
		return $raw . '-01-01T00:00:00.000Z';
	}
	$ts = strtotime( $raw );
	if ( $ts ) {
		return gmdate( 'Y-m-d', $ts ) . 'T00:00:00.000Z';
	}
	return $raw; // deixa como veio se não reconhecer o formato
}

function bandas_import_parse_tracklist( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '[]';
	}
	if ( '[' === $raw[0] ) {
		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			return wp_json_encode( api_normalize_album_tracklist( $decoded ), JSON_UNESCAPED_UNICODE );
		}
	}
	$tracks = array();
	foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}

		// formato colado do Discogs: "Nome<TAB>3:15"
		if ( false !== strpos( $line, "\t" ) ) {
			$parts = array_values( array_filter( array_map( 'trim', explode( "\t", $line ) ), function ( $p ) {
				return '' !== $p;
			} ) );
			$last = end( $parts );
			if ( count( $parts ) >= 2 && preg_match( '/^\d{1,3}:\d{2}$/', $last ) ) {
				$name = implode( ' ', array_slice( $parts, 0, -1 ) );
				// remove número de faixa no início SÓ quando seguido de ponto e espaço (ex: "1. Nome"),
				// pra não cortar dígitos que fazem parte do nome (ex: "4AM", "50,000 Kilowatts")
				$name = preg_replace( '/^\d+\.\s+/', '', $name );
				$tracks[] = array( 'name' => $name, 'duration' => $last );
				continue;
			}
		}

		// múltiplas faixas na mesma célula separadas por ";"
		foreach ( explode( ';', $line ) as $sub ) {
			$sub = trim( $sub );
			if ( '' === $sub ) {
				continue;
			}
			if ( preg_match( '/^(.*?)[\s-]+(\d{1,2}:\d{2})\s*$/', $sub, $m ) ) {
				$tracks[] = array( 'name' => trim( $m[1], " -" ), 'duration' => $m[2] );
			} else {
				$tracks[] = array( 'name' => $sub, 'duration' => '' );
			}
		}
	}
	return wp_json_encode( api_normalize_album_tracklist( $tracks ), JSON_UNESCAPED_UNICODE );
}

function bandas_import_build_links( $row, $map ) {
	$keys = array( 'amazon', 'deezer', 'lastfm', 'spotify', 'youtube', 'wikipedia' );
	$links = array();
	foreach ( $keys as $k ) {
		// coluna pode nem existir no $map, ou existir e vir vazia/nula na planilha — em qualquer
		// um desses casos o link fica null, sem gerar warning nem quebrar o JSON
		$col = $map[ $k ] ?? null;
		$val = ( $col && isset( $row[ $col ] ) ) ? trim( (string) $row[ $col ] ) : '';
		if ( 'amazon' === $k && '' !== $val ) {
			$val = api_shop_link( $val ); // só Amazon e Mercado Livre, com código de afiliado
		}
		$links[ $k ] = '' === $val ? null : $val;
	}
	return wp_json_encode( $links, JSON_UNESCAPED_UNICODE );
}