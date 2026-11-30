<?php
/**
 * Plugin Name: Polvor WP Posts
 * Description: Gerenciador de banners/CTAs por post e categoria com shortcodes [banner_inicio], [banner_meio], [banner_fim].
 * Version: 1.2.0
 * Requires at least: 5.8
 * Requires PHP: 7.2
 * Author: Lucas Ritter Dias
 * Author URI: https://github.com/lucaoritterdias
 * Text Domain: polvor-wp-posts
 */

if (!defined('ABSPATH')) {
    exit;
}

class Polvor_Banner_Manager {
    const VERSION = '1.2.0';
    const OPTION_SETTINGS = 'polvor_wp_posts_settings';
    const OPTION_VERSION = 'polvor_wp_posts_version';
    const PAGE_SLUG = 'polvor-wp-posts';
    const NONCE_ACTION = 'polvor_wp_posts_admin';
    const SYNC_BATCH_SIZE = 50;

    /** Specificity used to pick the best banner when more than one matches. */
    const MATCH_POST = 3;
    const MATCH_CATEGORY = 2;
    const MATCH_GLOBAL = 1;

    private $settings_cache = null;
    private $post_categories_cache = array();
    private $banner_cache = array();
    private $frontend_style_enqueued = false;

    public function __construct() {
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'maybe_upgrade'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('wp_ajax_polvor_search_posts', array($this, 'ajax_search_posts'));
        add_action('wp_ajax_polvor_sync_batch', array($this, 'ajax_sync_batch'));
        add_action('update_option_' . self::OPTION_SETTINGS, array($this, 'flush_runtime_cache'));
        add_action('add_option_' . self::OPTION_SETTINGS, array($this, 'flush_runtime_cache'));

        add_filter('wp_insert_post_data', array($this, 'add_shortcodes_on_save'), 20, 2);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_plugin_action_links'));

        add_shortcode('banner_inicio', array($this, 'shortcode_inicio'));
        add_shortcode('banner_meio', array($this, 'shortcode_meio'));
        add_shortcode('banner_fim', array($this, 'shortcode_fim'));
    }

    /* ---------------------------------------------------------------------
     * Setup
     * ------------------------------------------------------------------- */

    public static function activate() {
        // Settings are only needed when a shortcode renders, so keep them out of autoload.
        add_option(self::OPTION_SETTINGS, self::default_settings(), '', false);
        update_option(self::OPTION_VERSION, self::VERSION);
    }

    public static function default_settings() {
        return array(
            'persist_shortcodes' => 1,
            'banners' => array(),
        );
    }

    public function get_positions() {
        return array(
            'inicio' => __('Início', 'polvor-wp-posts'),
            'meio' => __('Meio', 'polvor-wp-posts'),
            'fim' => __('Fim', 'polvor-wp-posts'),
        );
    }

    public function maybe_upgrade() {
        if (get_option(self::OPTION_VERSION) === self::VERSION) {
            return;
        }

        // Older versions autoloaded the settings on every request; they are only needed by the shortcodes.
        $settings = get_option(self::OPTION_SETTINGS, null);
        if ($settings !== null) {
            if (function_exists('wp_set_option_autoload')) {
                wp_set_option_autoload(self::OPTION_SETTINGS, false);
            } else {
                delete_option(self::OPTION_SETTINGS);
                add_option(self::OPTION_SETTINGS, $settings, '', false);
            }
        }

        delete_option('polvor_wp_posts_autoload_optimized');
        update_option(self::OPTION_VERSION, self::VERSION);
    }

    public function flush_runtime_cache() {
        $this->settings_cache = null;
        $this->banner_cache = array();
    }

    public function add_settings_page() {
        add_menu_page(
            __('Smart Banners', 'polvor-wp-posts'),
            __('Smart Banners', 'polvor-wp-posts'),
            'manage_options',
            self::PAGE_SLUG,
            array($this, 'render_settings_page'),
            'dashicons-megaphone',
            26
        );
    }

    public function add_plugin_action_links($links) {
        $url = admin_url('admin.php?page=' . self::PAGE_SLUG);
        array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url($url), esc_html__('Gerenciar banners', 'polvor-wp-posts')));

        return $links;
    }

    public function register_settings() {
        register_setting('polvor_wp_posts', self::OPTION_SETTINGS, array(
            'type' => 'array',
            'sanitize_callback' => array($this, 'sanitize_settings'),
            'default' => self::default_settings(),
            'show_in_rest' => false,
        ));
    }

    public function enqueue_admin_assets($hook) {
        if ($hook !== 'toplevel_page_' . self::PAGE_SLUG) {
            return;
        }

        $base = plugin_dir_url(__FILE__) . 'assets/';
        $dir = plugin_dir_path(__FILE__) . 'assets/';
        $css_ver = self::VERSION . '.' . (int) @filemtime($dir . 'polvor-admin.css');
        $js_ver = self::VERSION . '.' . (int) @filemtime($dir . 'polvor-admin.js');

        wp_enqueue_media();
        wp_enqueue_style('polvor-wp-posts', $base . 'polvor-admin.css', array(), $css_ver);
        wp_enqueue_script('polvor-wp-posts', $base . 'polvor-admin.js', array('jquery'), $js_ver, true);
        wp_localize_script('polvor-wp-posts', 'PolvorWpPosts', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'positions' => $this->get_positions(),
            'i18n' => array(
                'untitled' => __('Banner sem nome', 'polvor-wp-posts'),
                'allPosts' => __('Todos os posts', 'polvor-wp-posts'),
                'postsCount' => __('%d post(s)', 'polvor-wp-posts'),
                'categoriesCount' => __('%d categoria(s)', 'polvor-wp-posts'),
                'from' => __('a partir de %s', 'polvor-wp-posts'),
                'until' => __('até %s', 'polvor-wp-posts'),
                'visible' => __('%1$d de %2$d banner(s)', 'polvor-wp-posts'),
                'confirmRemove' => __('Remover este banner? A remoção só é aplicada ao salvar.', 'polvor-wp-posts'),
                'selectImage' => __('Selecionar imagem do banner', 'polvor-wp-posts'),
                'useImage' => __('Usar imagem', 'polvor-wp-posts'),
                'searching' => __('Buscando...', 'polvor-wp-posts'),
                'noResults' => __('Nenhum post encontrado.', 'polvor-wp-posts'),
                'searchError' => __('Erro ao buscar posts. Tente novamente.', 'polvor-wp-posts'),
                'removePost' => __('Remover %s', 'polvor-wp-posts'),
                'alreadyAdded' => __('já adicionado', 'polvor-wp-posts'),
                'syncRunning' => __('Sincronizando... %1$d de %2$d posts', 'polvor-wp-posts'),
                'syncDone' => __('Sincronização concluída. %1$d post(s) verificados, %2$d atualizado(s).', 'polvor-wp-posts'),
                'syncError' => __('A sincronização foi interrompida. Tente novamente.', 'polvor-wp-posts'),
                'unsaved' => __('Existem alterações não salvas.', 'polvor-wp-posts'),
                'expand' => __('Expandir', 'polvor-wp-posts'),
                'collapse' => __('Recolher', 'polvor-wp-posts'),
            ),
        ));
    }

    /* ---------------------------------------------------------------------
     * Admin page
     * ------------------------------------------------------------------- */

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = $this->get_settings();
        $banners = $settings['banners'];
        $positions = $this->get_positions();
        $categories = get_categories(array(
            'hide_empty' => false,
            'orderby' => 'name',
        ));
        $post_titles = $this->get_selected_post_titles($banners);
        ?>
        <div class="wrap polvor-admin">
            <h1 class="screen-reader-text"><?php esc_html_e('Smart Banners', 'polvor-wp-posts'); ?></h1>
            <?php settings_errors(); ?>

            <header class="polvor-hero">
                <div>
                    <p class="polvor-hero-title"><?php esc_html_e('Smart Banners', 'polvor-wp-posts'); ?></p>
                    <p class="polvor-hero-subtitle"><?php esc_html_e('Central de campanhas: banners e CTAs segmentados por post e categoria.', 'polvor-wp-posts'); ?></p>
                </div>
                <div class="polvor-hero-stats" aria-live="polite">
                    <div class="polvor-stat"><span class="polvor-stat-value" data-stat="total">0</span><span class="polvor-stat-label"><?php esc_html_e('banners', 'polvor-wp-posts'); ?></span></div>
                    <div class="polvor-stat"><span class="polvor-stat-value" data-stat="active">0</span><span class="polvor-stat-label"><?php esc_html_e('ativos', 'polvor-wp-posts'); ?></span></div>
                    <?php foreach ($positions as $key => $label) : ?>
                        <div class="polvor-stat polvor-stat--pos"><span class="polvor-stat-value" data-stat="<?php echo esc_attr($key); ?>">0</span><span class="polvor-stat-label"><code>[banner_<?php echo esc_html($key); ?>]</code></span></div>
                    <?php endforeach; ?>
                </div>
            </header>

            <form method="post" action="options.php" class="polvor-form" novalidate>
                <?php settings_fields('polvor_wp_posts'); ?>

                <section class="polvor-panel" aria-labelledby="polvor-banners-title">
                    <div class="polvor-panel-head">
                        <div>
                            <h2 id="polvor-banners-title"><?php esc_html_e('Banners', 'polvor-wp-posts'); ?></h2>
                            <p class="polvor-muted"><?php esc_html_e('Sem posts e categorias selecionados, o banner vale para todos os posts. Quando vários banners servem ao mesmo post e posição, vence o mais específico (post > categoria > todos); em caso de empate, o que estiver mais acima na lista.', 'polvor-wp-posts'); ?></p>
                        </div>
                        <button type="button" class="button button-primary polvor-banner-add">
                            <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                            <?php esc_html_e('Novo banner', 'polvor-wp-posts'); ?>
                        </button>
                    </div>

                    <div class="polvor-toolbar" role="search">
                        <label class="polvor-toolbar-search">
                            <span class="screen-reader-text"><?php esc_html_e('Buscar banners', 'polvor-wp-posts'); ?></span>
                            <span class="dashicons dashicons-search" aria-hidden="true"></span>
                            <input type="search" class="polvor-banner-search" placeholder="<?php esc_attr_e('Buscar por nome, link, post ou categoria...', 'polvor-wp-posts'); ?>" />
                        </label>
                        <label>
                            <span class="screen-reader-text"><?php esc_html_e('Filtrar por status', 'polvor-wp-posts'); ?></span>
                            <select class="polvor-banner-status-filter">
                                <option value="all"><?php esc_html_e('Todos os status', 'polvor-wp-posts'); ?></option>
                                <option value="active"><?php esc_html_e('Ativos', 'polvor-wp-posts'); ?></option>
                                <option value="inactive"><?php esc_html_e('Inativos', 'polvor-wp-posts'); ?></option>
                            </select>
                        </label>
                        <label>
                            <span class="screen-reader-text"><?php esc_html_e('Filtrar por posição', 'polvor-wp-posts'); ?></span>
                            <select class="polvor-banner-position-filter">
                                <option value="all"><?php esc_html_e('Todas as posições', 'polvor-wp-posts'); ?></option>
                                <?php foreach ($positions as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <div class="polvor-toolbar-actions">
                            <button type="button" class="button-link polvor-expand-visible"><?php esc_html_e('Expandir todos', 'polvor-wp-posts'); ?></button>
                            <button type="button" class="button-link polvor-collapse-visible"><?php esc_html_e('Recolher todos', 'polvor-wp-posts'); ?></button>
                        </div>
                    </div>
                    <p class="polvor-banner-results polvor-muted" aria-live="polite"></p>

                    <div class="polvor-banner-list" data-next-index="<?php echo esc_attr(count($banners)); ?>">
                        <?php foreach ($banners as $index => $banner) : ?>
                            <?php $this->render_banner_card($index, $banner, $categories, $post_titles); ?>
                        <?php endforeach; ?>
                    </div>

                    <div class="polvor-empty-state"<?php echo empty($banners) ? '' : ' hidden'; ?>>
                        <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                        <p><?php esc_html_e('Nenhum banner cadastrado ainda.', 'polvor-wp-posts'); ?></p>
                        <button type="button" class="button button-primary polvor-banner-add"><?php esc_html_e('Criar primeiro banner', 'polvor-wp-posts'); ?></button>
                    </div>
                    <p class="polvor-no-match polvor-muted" hidden><?php esc_html_e('Nenhum banner corresponde aos filtros.', 'polvor-wp-posts'); ?></p>

                    <template id="polvor-banner-template">
                        <?php $this->render_banner_card('__INDEX__', array(), $categories, array(), true); ?>
                    </template>
                </section>

                <section class="polvor-panel" aria-labelledby="polvor-shortcodes-title">
                    <div class="polvor-panel-head">
                        <div>
                            <h2 id="polvor-shortcodes-title"><?php esc_html_e('Inserção automática dos shortcodes', 'polvor-wp-posts'); ?></h2>
                            <p class="polvor-muted"><?php esc_html_e('Os shortcodes são gravados no conteúdo do post: [banner_inicio] antes do primeiro H2, [banner_meio] antes do H2 central e [banner_fim] antes do último H2. Sem H2, usam início, meio (entre parágrafos) e fim do texto.', 'polvor-wp-posts'); ?></p>
                        </div>
                    </div>
                    <label class="polvor-toggle-row">
                        <input type="checkbox" name="<?php echo esc_attr(self::OPTION_SETTINGS); ?>[persist_shortcodes]" value="1" <?php checked(!empty($settings['persist_shortcodes'])); ?> />
                        <span>
                            <strong><?php esc_html_e('Inserir shortcodes ao salvar posts', 'polvor-wp-posts'); ?></strong>
                            <span class="polvor-muted"><?php esc_html_e('Shortcodes que já existem no post são respeitados e não são duplicados.', 'polvor-wp-posts'); ?></span>
                        </span>
                    </label>
                    <div class="polvor-sync">
                        <button type="button" class="button polvor-sync-start">
                            <span class="dashicons dashicons-update" aria-hidden="true"></span>
                            <?php esc_html_e('Sincronizar posts existentes', 'polvor-wp-posts'); ?>
                        </button>
                        <div class="polvor-sync-progress" hidden>
                            <div class="polvor-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
                        </div>
                        <p class="polvor-sync-status polvor-muted" aria-live="polite"><?php esc_html_e('Processa os posts em lotes, sem criar revisões nem alterar a data de modificação.', 'polvor-wp-posts'); ?></p>
                    </div>
                </section>

                <div class="polvor-savebar">
                    <span class="polvor-savebar-status" aria-live="polite"></span>
                    <?php submit_button(__('Salvar alterações', 'polvor-wp-posts'), 'primary', 'submit', false); ?>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * Load the titles of every post selected in any banner with a single query.
     */
    private function get_selected_post_titles($banners) {
        $ids = array();
        foreach ($banners as $banner) {
            $ids = array_merge($ids, $banner['posts']);
        }
        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        if (empty($ids)) {
            return array();
        }

        _prime_post_caches($ids, false, false);

        $titles = array();
        foreach ($ids as $id) {
            $post = get_post($id);
            if ($post instanceof WP_Post) {
                $titles[$id] = $post->post_title !== '' ? $post->post_title : sprintf(__('(sem título) #%d', 'polvor-wp-posts'), $id);
            } else {
                $titles[$id] = sprintf(__('Post removido #%d', 'polvor-wp-posts'), $id);
            }
        }

        return $titles;
    }

    private function render_banner_card($index, $banner, $categories, $post_titles, $is_template = false) {
        $banner = $this->normalize_banner($banner);
        $positions = $this->get_positions();
        $name_prefix = sprintf('%s[banners][%s]', self::OPTION_SETTINGS, $index);
        $id_prefix = 'polvor-b' . $index . '-';
        $image_url = $this->get_banner_image_url($banner, 'medium');
        $collapsed = !$is_template;
        ?>
        <article class="polvor-card<?php echo $collapsed ? ' is-collapsed' : ''; ?>" data-index="<?php echo esc_attr($index); ?>">
            <div class="polvor-card-head">
                <button type="button" class="polvor-card-toggle" aria-expanded="<?php echo $collapsed ? 'false' : 'true'; ?>" aria-controls="<?php echo esc_attr($id_prefix . 'body'); ?>">
                    <span class="polvor-card-thumb">
                        <?php if ($image_url) : ?>
                            <img src="<?php echo esc_url($image_url); ?>" alt="" loading="lazy" />
                        <?php else : ?>
                            <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                        <?php endif; ?>
                    </span>
                    <span class="polvor-card-titles">
                        <span class="polvor-card-name"><?php echo esc_html($banner['name'] !== '' ? $banner['name'] : __('Banner sem nome', 'polvor-wp-posts')); ?></span>
                        <span class="polvor-card-meta">
                            <span class="polvor-pill polvor-card-position"></span>
                            <span class="polvor-card-target"></span>
                            <span class="polvor-card-schedule"></span>
                        </span>
                    </span>
                    <span class="dashicons dashicons-arrow-down-alt2 polvor-card-chevron" aria-hidden="true"></span>
                </button>

                <label class="polvor-switch" title="<?php esc_attr_e('Ativo', 'polvor-wp-posts'); ?>">
                    <input type="checkbox" class="polvor-field-enabled" name="<?php echo esc_attr($name_prefix); ?>[enabled]" value="1" <?php checked($banner['enabled'], 1); ?> />
                    <span class="polvor-switch-track" aria-hidden="true"></span>
                    <span class="screen-reader-text"><?php esc_html_e('Banner ativo', 'polvor-wp-posts'); ?></span>
                </label>

                <div class="polvor-card-actions">
                    <button type="button" class="polvor-icon-btn polvor-banner-up" aria-label="<?php esc_attr_e('Mover para cima', 'polvor-wp-posts'); ?>" title="<?php esc_attr_e('Mover para cima', 'polvor-wp-posts'); ?>"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>
                    <button type="button" class="polvor-icon-btn polvor-banner-down" aria-label="<?php esc_attr_e('Mover para baixo', 'polvor-wp-posts'); ?>" title="<?php esc_attr_e('Mover para baixo', 'polvor-wp-posts'); ?>"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>
                    <button type="button" class="polvor-icon-btn polvor-banner-duplicate" aria-label="<?php esc_attr_e('Duplicar', 'polvor-wp-posts'); ?>" title="<?php esc_attr_e('Duplicar', 'polvor-wp-posts'); ?>"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
                    <button type="button" class="polvor-icon-btn polvor-icon-btn--danger polvor-banner-remove" aria-label="<?php esc_attr_e('Remover', 'polvor-wp-posts'); ?>" title="<?php esc_attr_e('Remover', 'polvor-wp-posts'); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
                </div>
            </div>

            <div class="polvor-card-body" id="<?php echo esc_attr($id_prefix . 'body'); ?>">
                <div class="polvor-grid">
                    <fieldset class="polvor-fieldset">
                        <legend><?php esc_html_e('Conteúdo', 'polvor-wp-posts'); ?></legend>

                        <div class="polvor-field">
                            <label for="<?php echo esc_attr($id_prefix . 'name'); ?>"><?php esc_html_e('Nome interno', 'polvor-wp-posts'); ?></label>
                            <input type="text" id="<?php echo esc_attr($id_prefix . 'name'); ?>" class="widefat polvor-field-name" name="<?php echo esc_attr($name_prefix); ?>[name]" value="<?php echo esc_attr($banner['name']); ?>" maxlength="120" placeholder="<?php esc_attr_e('Ex.: Black Friday – topo dos posts', 'polvor-wp-posts'); ?>" />
                        </div>

                        <div class="polvor-field polvor-image-field">
                            <span class="polvor-label"><?php esc_html_e('Imagem', 'polvor-wp-posts'); ?></span>
                            <div class="polvor-image-preview<?php echo $image_url ? '' : ' is-empty'; ?>">
                                <?php if ($image_url) : ?>
                                    <img src="<?php echo esc_url($image_url); ?>" alt="" loading="lazy" />
                                <?php endif; ?>
                                <button type="button" class="polvor-image-placeholder polvor-image-select" <?php echo $image_url ? 'hidden' : ''; ?>>
                                    <span class="dashicons dashicons-upload" aria-hidden="true"></span>
                                    <?php esc_html_e('Selecionar imagem', 'polvor-wp-posts'); ?>
                                </button>
                            </div>
                            <div class="polvor-image-actions">
                                <button type="button" class="button polvor-image-select"><?php esc_html_e('Trocar imagem', 'polvor-wp-posts'); ?></button>
                                <button type="button" class="button-link polvor-image-remove"><?php esc_html_e('Remover imagem', 'polvor-wp-posts'); ?></button>
                            </div>
                            <input type="hidden" class="polvor-field-image-id" name="<?php echo esc_attr($name_prefix); ?>[image_id]" value="<?php echo esc_attr($banner['image_id'] ? $banner['image_id'] : ''); ?>" />
                            <details class="polvor-details">
                                <summary><?php esc_html_e('Usar URL externa', 'polvor-wp-posts'); ?></summary>
                                <input type="url" class="widefat polvor-field-image" name="<?php echo esc_attr($name_prefix); ?>[image]" value="<?php echo esc_attr($banner['image']); ?>" placeholder="https://" aria-label="<?php esc_attr_e('URL da imagem', 'polvor-wp-posts'); ?>" />
                            </details>
                        </div>

                        <div class="polvor-field">
                            <label for="<?php echo esc_attr($id_prefix . 'alt'); ?>"><?php esc_html_e('Texto alternativo', 'polvor-wp-posts'); ?></label>
                            <input type="text" id="<?php echo esc_attr($id_prefix . 'alt'); ?>" class="widefat" name="<?php echo esc_attr($name_prefix); ?>[alt]" value="<?php echo esc_attr($banner['alt']); ?>" maxlength="250" />
                            <p class="polvor-hint"><?php esc_html_e('Descreva o banner para leitores de tela e SEO. Em branco, usa o texto alternativo da mídia.', 'polvor-wp-posts'); ?></p>
                        </div>

                        <div class="polvor-field">
                            <label for="<?php echo esc_attr($id_prefix . 'link'); ?>"><?php esc_html_e('Link ao clicar', 'polvor-wp-posts'); ?></label>
                            <input type="url" id="<?php echo esc_attr($id_prefix . 'link'); ?>" class="widefat polvor-field-link" name="<?php echo esc_attr($name_prefix); ?>[link]" value="<?php echo esc_attr($banner['link']); ?>" placeholder="https://" />
                            <label class="polvor-check">
                                <input type="checkbox" name="<?php echo esc_attr($name_prefix); ?>[new_tab]" value="1" <?php checked($banner['new_tab'], 1); ?> />
                                <?php esc_html_e('Abrir em nova aba', 'polvor-wp-posts'); ?>
                            </label>
                            <label class="polvor-check">
                                <input type="checkbox" name="<?php echo esc_attr($name_prefix); ?>[sponsored]" value="1" <?php checked($banner['sponsored'], 1); ?> />
                                <?php esc_html_e('Link patrocinado (rel="sponsored nofollow")', 'polvor-wp-posts'); ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="polvor-fieldset">
                        <legend><?php esc_html_e('Exibição', 'polvor-wp-posts'); ?></legend>

                        <div class="polvor-field">
                            <span class="polvor-label"><?php esc_html_e('Posição', 'polvor-wp-posts'); ?></span>
                            <div class="polvor-segmented" role="radiogroup">
                                <?php foreach ($positions as $key => $label) : ?>
                                    <label>
                                        <input type="radio" class="polvor-field-position" name="<?php echo esc_attr($name_prefix); ?>[position]" value="<?php echo esc_attr($key); ?>" data-label="<?php echo esc_attr($label); ?>" <?php checked($banner['position'], $key); ?> />
                                        <span><?php echo esc_html($label); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="polvor-field polvor-dates">
                            <div>
                                <label for="<?php echo esc_attr($id_prefix . 'start'); ?>"><?php esc_html_e('Início da exibição', 'polvor-wp-posts'); ?></label>
                                <input type="date" id="<?php echo esc_attr($id_prefix . 'start'); ?>" class="polvor-field-start" name="<?php echo esc_attr($name_prefix); ?>[start]" value="<?php echo esc_attr($banner['start']); ?>" />
                            </div>
                            <div>
                                <label for="<?php echo esc_attr($id_prefix . 'end'); ?>"><?php esc_html_e('Fim da exibição', 'polvor-wp-posts'); ?></label>
                                <input type="date" id="<?php echo esc_attr($id_prefix . 'end'); ?>" class="polvor-field-end" name="<?php echo esc_attr($name_prefix); ?>[end]" value="<?php echo esc_attr($banner['end']); ?>" />
                            </div>
                        </div>
                        <p class="polvor-hint"><?php esc_html_e('Opcional. Datas no fuso horário do site; em branco, sem limite.', 'polvor-wp-posts'); ?></p>

                        <div class="polvor-field">
                            <label for="<?php echo esc_attr($id_prefix . 'post-search'); ?>"><?php esc_html_e('Posts específicos', 'polvor-wp-posts'); ?></label>
                            <div class="polvor-post-picker">
                                <input type="search" id="<?php echo esc_attr($id_prefix . 'post-search'); ?>" class="widefat polvor-post-search" placeholder="<?php esc_attr_e('Buscar post por título ou ID...', 'polvor-wp-posts'); ?>" autocomplete="off" />
                                <ul class="polvor-post-results" role="listbox" hidden></ul>
                            </div>
                            <ul class="polvor-chips polvor-post-chips">
                                <?php foreach ($banner['posts'] as $post_id) : ?>
                                    <?php $this->render_post_chip($name_prefix, $post_id, isset($post_titles[$post_id]) ? $post_titles[$post_id] : '#' . $post_id); ?>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <div class="polvor-field">
                            <div class="polvor-field-head">
                                <span class="polvor-label"><?php esc_html_e('Categorias', 'polvor-wp-posts'); ?></span>
                                <button type="button" class="button-link polvor-categories-clear"><?php esc_html_e('Limpar', 'polvor-wp-posts'); ?></button>
                            </div>
                            <?php if (count($categories) > 8) : ?>
                                <input type="search" class="widefat polvor-category-filter" placeholder="<?php esc_attr_e('Filtrar categorias...', 'polvor-wp-posts'); ?>" aria-label="<?php esc_attr_e('Filtrar categorias', 'polvor-wp-posts'); ?>" />
                            <?php endif; ?>
                            <div class="polvor-checkbox-list">
                                <?php foreach ($categories as $category) : ?>
                                    <label class="polvor-check">
                                        <input type="checkbox" class="polvor-field-category" name="<?php echo esc_attr($name_prefix); ?>[categories][]" value="<?php echo esc_attr($category->term_id); ?>" <?php checked(in_array((int) $category->term_id, $banner['categories'], true)); ?> />
                                        <span class="polvor-check-label"><?php echo esc_html($category->name); ?></span>
                                        <span class="polvor-check-count"><?php echo esc_html(number_format_i18n($category->count)); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </fieldset>
                </div>
            </div>
        </article>
        <?php
    }

    private function render_post_chip($name_prefix, $post_id, $title) {
        ?>
        <li class="polvor-chip" data-post-id="<?php echo esc_attr($post_id); ?>">
            <span class="polvor-chip-label"><?php echo esc_html($title); ?></span>
            <button type="button" class="polvor-chip-remove" aria-label="<?php echo esc_attr(sprintf(__('Remover %s', 'polvor-wp-posts'), $title)); ?>"><span aria-hidden="true">&times;</span></button>
            <input type="hidden" name="<?php echo esc_attr($name_prefix); ?>[posts][]" value="<?php echo esc_attr($post_id); ?>" />
        </li>
        <?php
    }

    /* ---------------------------------------------------------------------
     * Sanitization / data model
     * ------------------------------------------------------------------- */

    private function normalize_banner($banner) {
        $banner = is_array($banner) ? $banner : array();
        $positions = $this->get_positions();
        $position = $this->string_value($banner, 'position');

        return array(
            'name' => $this->string_value($banner, 'name'),
            'enabled' => !empty($banner['enabled']) ? 1 : 0,
            'image_id' => isset($banner['image_id']) && is_scalar($banner['image_id']) ? absint($banner['image_id']) : 0,
            'image' => $this->string_value($banner, 'image'),
            'alt' => $this->string_value($banner, 'alt'),
            'link' => $this->string_value($banner, 'link'),
            'new_tab' => !empty($banner['new_tab']) ? 1 : 0,
            'sponsored' => !empty($banner['sponsored']) ? 1 : 0,
            'position' => isset($positions[$position]) ? $position : 'inicio',
            'posts' => $this->id_list($banner, 'posts'),
            'categories' => $this->id_list($banner, 'categories'),
            'start' => $this->string_value($banner, 'start'),
            'end' => $this->string_value($banner, 'end'),
        );
    }

    private function string_value($data, $key) {
        return isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
    }

    private function id_list($data, $key) {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return array();
        }
        $ids = array_filter($data[$key], 'is_scalar');

        return array_values(array_filter(array_map('absint', $ids)));
    }

    public function sanitize_settings($input) {
        $output = self::default_settings();

        if (!is_array($input)) {
            return $output;
        }

        $output['persist_shortcodes'] = !empty($input['persist_shortcodes']) ? 1 : 0;

        if (empty($input['banners']) || !is_array($input['banners'])) {
            return $output;
        }

        foreach ($input['banners'] as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            // options.php has already unslashed the submitted values.
            $banner = $this->normalize_banner($raw);
            $banner['name'] = sanitize_text_field($banner['name']);
            $banner['alt'] = sanitize_text_field($banner['alt']);
            $banner['link'] = $this->sanitize_http_url($banner['link']);
            $banner['image'] = $this->sanitize_http_url($banner['image']);
            $banner['posts'] = array_values(array_unique($banner['posts']));
            $banner['categories'] = array_values(array_unique($banner['categories']));
            $banner['start'] = $this->sanitize_date($banner['start']);
            $banner['end'] = $this->sanitize_date($banner['end']);

            if ($banner['start'] !== '' && $banner['end'] !== '' && $banner['end'] < $banner['start']) {
                list($banner['start'], $banner['end']) = array($banner['end'], $banner['start']);
            }

            if ($banner['image_id'] && !wp_attachment_is_image($banner['image_id'])) {
                $banner['image_id'] = 0;
            }
            if (!$banner['image_id'] && $banner['image'] !== '') {
                $banner['image_id'] = (int) attachment_url_to_postid($banner['image']);
            }
            if ($banner['image_id']) {
                $attachment_url = wp_get_attachment_url($banner['image_id']);
                $banner['image'] = $attachment_url ? $this->sanitize_http_url($attachment_url) : $banner['image'];
            }

            // Skip cards that were added but never filled in.
            if ($banner['name'] === '' && $banner['image'] === '' && $banner['link'] === '') {
                continue;
            }

            $output['banners'][] = $banner;
        }

        return $output;
    }

    private function sanitize_http_url($url) {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        return esc_url_raw($url, array('http', 'https'));
    }

    private function sanitize_date($date) {
        $date = trim((string) $date);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return '';
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : '';
    }

    private function get_settings() {
        if ($this->settings_cache !== null) {
            return $this->settings_cache;
        }

        $settings = get_option(self::OPTION_SETTINGS, self::default_settings());
        if (!is_array($settings)) {
            $settings = self::default_settings();
        }

        $banners = isset($settings['banners']) && is_array($settings['banners']) ? $settings['banners'] : array();
        $this->settings_cache = array(
            'persist_shortcodes' => !empty($settings['persist_shortcodes']) ? 1 : 0,
            'banners' => array_values(array_map(array($this, 'normalize_banner'), $banners)),
        );

        return $this->settings_cache;
    }

    /* ---------------------------------------------------------------------
     * Front-end rendering
     * ------------------------------------------------------------------- */

    public function shortcode_inicio($atts = array()) {
        return $this->render_shortcode('inicio');
    }

    public function shortcode_meio($atts = array()) {
        return $this->render_shortcode('meio');
    }

    public function shortcode_fim($atts = array()) {
        return $this->render_shortcode('fim');
    }

    private function render_shortcode($position) {
        if (!is_singular('post') || is_feed()) {
            return '';
        }

        $post_id = (int) get_the_ID();
        if (!$post_id) {
            return '';
        }

        return $this->get_banner_markup_for_post($post_id, $position);
    }

    private function get_banner_markup_for_post($post_id, $position) {
        $banner = $this->get_banner_for_post($post_id, $position);
        if (empty($banner)) {
            return '';
        }

        $alt = $banner['alt'];
        $img = '';
        if ($banner['image_id']) {
            $attrs = array(
                'class' => 'polvor-banner-img',
                'decoding' => 'async',
            );
            if ($alt !== '') {
                $attrs['alt'] = $alt;
            }
            $img = wp_get_attachment_image($banner['image_id'], 'full', false, $attrs);
        }
        if ($img === '' && $banner['image'] !== '') {
            $img = sprintf(
                '<img src="%s" alt="%s" class="polvor-banner-img" loading="lazy" decoding="async" />',
                esc_url($banner['image']),
                esc_attr($alt)
            );
        }
        if ($img === '') {
            return '';
        }

        if ($banner['link'] !== '') {
            $rel = array();
            if ($banner['new_tab']) {
                $rel[] = 'noopener';
            }
            if ($banner['sponsored']) {
                $rel[] = 'sponsored';
                $rel[] = 'nofollow';
            }

            $img = sprintf(
                '<a href="%s" class="polvor-banner-link"%s%s>%s</a>',
                esc_url($banner['link']),
                $banner['new_tab'] ? ' target="_blank"' : '',
                $rel ? ' rel="' . esc_attr(implode(' ', $rel)) . '"' : '',
                $img
            );
        }

        $this->enqueue_frontend_style();

        $markup = sprintf(
            '<div class="polvor-banner polvor-banner-%s">%s</div>',
            esc_attr($position),
            $img
        );

        /**
         * Filters the banner HTML rendered by the shortcodes.
         *
         * @param string $markup   Banner HTML.
         * @param array  $banner   Banner data.
         * @param string $position inicio|meio|fim.
         * @param int    $post_id  Current post ID.
         */
        return apply_filters('polvor_banner_markup', $markup, $banner, $position, $post_id);
    }

    private function enqueue_frontend_style() {
        if ($this->frontend_style_enqueued) {
            return;
        }
        $this->frontend_style_enqueued = true;

        wp_register_style('polvor-banners', false, array(), self::VERSION);
        wp_enqueue_style('polvor-banners');
        wp_add_inline_style('polvor-banners', '.polvor-banner{margin:1.5em 0;text-align:center;clear:both}.polvor-banner a{display:inline-block}.polvor-banner img{display:block;max-width:100%;height:auto;margin:0 auto}');
    }

    private function get_banner_image_url($banner, $size = 'full') {
        if (!empty($banner['image_id'])) {
            $src = wp_get_attachment_image_url($banner['image_id'], $size);
            if ($src) {
                return $src;
            }
        }

        return !empty($banner['image']) ? $banner['image'] : '';
    }

    private function get_banner_for_post($post_id, $position) {
        $cache_key = $post_id . ':' . $position;
        if (array_key_exists($cache_key, $this->banner_cache)) {
            return $this->banner_cache[$cache_key];
        }

        $settings = $this->get_settings();
        $today = current_time('Y-m-d');
        $best = array();
        $best_score = 0;
        $post_categories = null;

        foreach ($settings['banners'] as $banner) {
            if (!$banner['enabled'] || $banner['position'] !== $position) {
                continue;
            }
            if (!$banner['image_id'] && $banner['image'] === '') {
                continue;
            }
            if (($banner['start'] !== '' && $today < $banner['start']) || ($banner['end'] !== '' && $today > $banner['end'])) {
                continue;
            }

            $score = 0;
            if (empty($banner['posts']) && empty($banner['categories'])) {
                $score = self::MATCH_GLOBAL;
            } elseif (in_array($post_id, $banner['posts'], true)) {
                $score = self::MATCH_POST;
            } elseif (!empty($banner['categories'])) {
                if ($post_categories === null) {
                    $post_categories = $this->get_post_categories($post_id);
                }
                if (array_intersect($banner['categories'], $post_categories)) {
                    $score = self::MATCH_CATEGORY;
                }
            }

            // Strictly greater keeps list order as the tie-breaker.
            if ($score > $best_score) {
                $best = $banner;
                $best_score = $score;
                if ($score === self::MATCH_POST) {
                    break;
                }
            }
        }

        $this->banner_cache[$cache_key] = $best;

        return $best;
    }

    private function get_post_categories($post_id) {
        if (!array_key_exists($post_id, $this->post_categories_cache)) {
            // get_the_terms() uses the term cache primed by the main query.
            $terms = get_the_terms($post_id, 'category');
            $this->post_categories_cache[$post_id] = (is_array($terms)) ? array_map('intval', wp_list_pluck($terms, 'term_id')) : array();
        }

        return $this->post_categories_cache[$post_id];
    }

    /* ---------------------------------------------------------------------
     * Shortcode persistence
     * ------------------------------------------------------------------- */

    /**
     * Adds missing shortcodes to the content before the post is written,
     * avoiding a second wp_update_post() call (and an extra revision).
     */
    public function add_shortcodes_on_save($data, $postarr) {
        if (!isset($data['post_type'], $data['post_content']) || $data['post_type'] !== 'post') {
            return $data;
        }
        if (in_array($data['post_status'], array('auto-draft', 'trash', 'inherit'), true)) {
            return $data;
        }
        if (!$this->is_persist_shortcodes_enabled()) {
            return $data;
        }

        $content = wp_unslash($data['post_content']);
        $updated = $this->insert_missing_shortcode_tokens($content);
        if ($updated !== $content) {
            $data['post_content'] = wp_slash($updated);
        }

        return $data;
    }

    private function is_persist_shortcodes_enabled() {
        $settings = $this->get_settings();

        return !empty($settings['persist_shortcodes']);
    }

    private function insert_missing_shortcode_tokens($content) {
        // Empty drafts: wait for real content so the right format (blocks/classic) is detected.
        if (trim((string) $content) === '') {
            return $content;
        }

        $missing = array();
        foreach (array_keys($this->get_positions()) as $position) {
            if (!has_shortcode($content, 'banner_' . $position)) {
                $missing[$position] = '[banner_' . $position . ']';
            }
        }
        if (empty($missing)) {
            return $content;
        }

        $is_blocks = function_exists('has_blocks') && has_blocks($content);
        $length = strlen($content);
        $anchors = $this->find_heading_offsets($content, $is_blocks);
        $targets = array();

        if (!empty($anchors)) {
            $count = count($anchors);
            $map = array(
                'inicio' => $anchors[0],
                'meio' => $anchors[(int) floor($count / 2)],
                'fim' => $anchors[$count - 1],
            );
            foreach ($missing as $position => $token) {
                $targets[$position] = $map[$position];
            }
        } else {
            $boundaries = $this->find_paragraph_boundaries($content, $is_blocks);
            foreach ($missing as $position => $token) {
                if ($position === 'inicio') {
                    $targets[$position] = 0;
                } elseif ($position === 'meio' && !empty($boundaries)) {
                    $targets[$position] = $boundaries[(int) ceil(count($boundaries) / 2) - 1];
                } else {
                    $targets[$position] = $length;
                }
            }
        }

        // Group tokens by offset, preserving inicio > meio > fim order.
        $inserts = array();
        foreach ($targets as $position => $offset) {
            $inserts[$offset] = (isset($inserts[$offset]) ? $inserts[$offset] : '') . $this->wrap_token($missing[$position], $is_blocks);
        }
        krsort($inserts, SORT_NUMERIC);

        foreach ($inserts as $offset => $markup) {
            $markup = preg_replace("/\n{3,}/", "\n\n", $markup);
            if ($offset === 0) {
                $markup = ltrim($markup);
            }
            if ($offset >= $length) {
                $markup = rtrim($markup) . "\n";
            }
            $content = substr_replace($content, $markup, $offset, 0);
        }

        return $content;
    }

    private function wrap_token($token, $is_blocks) {
        if ($is_blocks) {
            return "\n\n<!-- wp:shortcode -->\n" . $token . "\n<!-- /wp:shortcode -->\n\n";
        }

        return "\n\n" . $token . "\n\n";
    }

    /**
     * Offsets where content can be inserted right before each H2.
     * For block content the insertion happens before the heading block comment,
     * so the heading block markup stays valid.
     */
    private function find_heading_offsets($content, $is_blocks) {
        $pattern = $is_blocks
            ? '/<!--\s+wp:heading\b(?:(?!-->).)*-->\s*<h2\b/is'
            : '/<h2\b[^>]*>/i';

        if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
            return array();
        }

        return array_map('intval', wp_list_pluck($matches[0], 1));
    }

    /**
     * Offsets right after each paragraph, used when the post has no H2.
     */
    private function find_paragraph_boundaries($content, $is_blocks) {
        $needle = $is_blocks ? '<!-- /wp:paragraph -->' : '</p>';
        $offsets = array();
        $pos = 0;
        while (($found = stripos($content, $needle, $pos)) !== false) {
            $pos = $found + strlen($needle);
            $offsets[] = $pos;
        }

        return $offsets;
    }

    /* ---------------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------------- */

    private function verify_ajax_request() {
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'polvor-wp-posts')), 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Permissão negada.', 'polvor-wp-posts')), 403);
        }
    }

    public function ajax_search_posts() {
        $this->verify_ajax_request();

        $term = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : '';
        $term = trim($term);
        $args = array(
            'post_type' => 'post',
            'post_status' => array('publish', 'future', 'draft', 'pending', 'private'),
            'posts_per_page' => 20,
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'orderby' => 'date',
            'order' => 'DESC',
        );

        if (ctype_digit($term)) {
            $args['post__in'] = array((int) $term);
        } elseif ($term !== '') {
            $args['s'] = $term;
            $args['search_columns'] = array('post_title');
        }

        $results = array();
        foreach (get_posts($args) as $post) {
            $status = get_post_status_object($post->post_status);
            $results[] = array(
                'id' => (int) $post->ID,
                'title' => $post->post_title !== '' ? $post->post_title : sprintf(__('(sem título) #%d', 'polvor-wp-posts'), $post->ID),
                'date' => get_the_date('', $post),
                'status' => ($post->post_status === 'publish' || !$status) ? '' : $status->label,
            );
        }

        wp_send_json_success($results);
    }

    public function ajax_sync_batch() {
        $this->verify_ajax_request();

        global $wpdb;

        $page = isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
        $query = new WP_Query(array(
            'post_type' => 'post',
            'post_status' => array('publish', 'future', 'draft', 'pending', 'private'),
            'fields' => 'ids',
            'posts_per_page' => self::SYNC_BATCH_SIZE,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'suppress_filters' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));

        $ids = array_map('intval', $query->posts);
        $updated = 0;
        if ($ids) {
            _prime_post_caches($ids, false, false);
        }

        foreach ($ids as $post_id) {
            $post = get_post($post_id);
            if (!$post instanceof WP_Post) {
                continue;
            }

            $content = $this->insert_missing_shortcode_tokens($post->post_content);
            if ($content === $post->post_content) {
                continue;
            }

            // Direct update: no revision, no change to post_modified, no kses re-filtering.
            $result = $wpdb->update(
                $wpdb->posts,
                array('post_content' => $content),
                array('ID' => $post_id),
                array('%s'),
                array('%d')
            );
            if ($result) {
                clean_post_cache($post_id);
                $updated++;
            }
        }

        $total = (int) $query->found_posts;
        wp_send_json_success(array(
            'page' => $page,
            'total' => $total,
            'processed' => min($total, $page * self::SYNC_BATCH_SIZE),
            'updated' => $updated,
            'done' => $page >= (int) $query->max_num_pages,
        ));
    }
}

register_activation_hook(__FILE__, array('Polvor_Banner_Manager', 'activate'));
new Polvor_Banner_Manager();
