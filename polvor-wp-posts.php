<?php
/**
 * Plugin Name: Polvor WP Posts
 * Description: Gerenciador de banners/CTAs por post e categoria com shortcodes [banner_inicio], [banner_meio], [banner_fim].
 * Version: 1.1.1
 * Author: Lucas Ritter Dias
 * Author URI: https://github.com/lucaoritterdias
 * Text Domain: polvor-wp-posts
 */

if (!defined('ABSPATH')) {
    exit;
}

class Polvor_Banner_Manager {
    const OPTION_SETTINGS = 'polvor_wp_posts_settings';

    private $positions = array(
        'inicio' => 'Inicio',
        'meio' => 'Meio',
        'fim' => 'Fim',
    );
    private $settings_cache = null;
    private $post_categories_cache = array();
    private $banner_cache = array();

    public function __construct() {
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'optimize_settings_autoload'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('save_post_post', array($this, 'sync_shortcodes_on_post_save'), 20, 3);
        add_action('admin_post_polvor_sync_shortcodes', array($this, 'handle_sync_shortcodes_request'));

        add_shortcode('banner_inicio', array($this, 'shortcode_inicio'));
        add_shortcode('banner_meio', array($this, 'shortcode_meio'));
        add_shortcode('banner_fim', array($this, 'shortcode_fim'));
    }

    public function add_settings_page() {
        add_menu_page(
            'Polvor WP Posts',
            'Polvor WP Posts',
            'manage_options',
            'polvor-wp-posts',
            array($this, 'render_settings_page'),
            'dashicons-megaphone',
            26
        );
    }

    public function register_settings() {
        register_setting('polvor_wp_posts', self::OPTION_SETTINGS, array(
            'type' => 'array',
            'sanitize_callback' => array($this, 'sanitize_settings'),
            'default' => array(
                'persist_shortcodes' => 1,
                'banners' => array(),
            ),
        ));
    }

    public function enqueue_admin_assets($hook) {
        if ($hook !== 'settings_page_polvor-wp-posts' && $hook !== 'toplevel_page_polvor-wp-posts') {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_style('polvor-wp-posts', plugins_url('assets/polvor-admin.css', __FILE__), array(), '1.1.2');
        wp_enqueue_script('polvor-wp-posts', plugins_url('assets/polvor-admin.js', __FILE__), array('jquery'), '1.1.2', true);
        wp_localize_script('polvor-wp-posts', 'PolvorWpPosts', array(
            'positions' => $this->positions,
        ));
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = get_option(self::OPTION_SETTINGS, array(
            'persist_shortcodes' => 1,
            'banners' => array(),
        ));
        $banners = isset($settings['banners']) && is_array($settings['banners']) ? $settings['banners'] : array();
        $persist_shortcodes = !empty($settings['persist_shortcodes']) ? 1 : 0;
        $next_index = count($banners);

        $posts = get_posts(array(
            'post_type' => 'post',
            'posts_per_page' => 200,
            'orderby' => 'date',
            'order' => 'DESC',
            'post_status' => 'publish',
        ));
        $categories = get_categories(array('hide_empty' => false));
        $active_banners = array();
        foreach ($banners as $banner_index => $banner_item) {
            if (!empty($banner_item['enabled'])) {
                $active_banners[] = array(
                    'index' => $banner_index,
                    'banner' => $banner_item,
                );
            }
        }
        ?>
        <div class="wrap polvor-admin">
            <?php if (isset($_GET['polvor_synced'])) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php echo esc_html(sprintf('Sincronizacao concluida. Posts atualizados: %d.', absint($_GET['polvor_synced']))); ?></p>
                </div>
            <?php endif; ?>
            <div class="polvor-hero">
                <div>
                    <h1>Polvor WP Posts</h1>
                    <p class="polvor-hero-subtitle">Central de campanhas para banners/CTAs com segmentacao por posts e categorias.</p>
                </div>
                <div class="polvor-hero-actions">
                    <span class="polvor-badge">Shortcodes</span>
                    <code>[banner_inicio]</code>
                    <code>[banner_meio]</code>
                    <code>[banner_fim]</code>
                </div>
            </div>
            <p class="polvor-help">Crie banners e selecione onde eles aparecem. Se nenhum post/categoria for selecionado, o banner vale para todos os posts.</p>
            <form method="post" action="options.php">
                <?php settings_fields('polvor_wp_posts'); ?>

                <div class="polvor-section">
                    <h2>Persistencia de shortcodes</h2>
                    <label class="polvor-inline">
                        <input type="checkbox" name="polvor_wp_posts_settings[persist_shortcodes]" value="1" <?php checked($persist_shortcodes, 1); ?> />
                        Gravar shortcodes no post ao salvar
                    </label>
                    <p class="description">Recomendado para performance: o plugin insere e mantem [banner_inicio], [banner_meio] e [banner_fim] ao salvar.</p>
                    <p class="description">Para aplicar em posts antigos, use o botao abaixo.</p>
                    <?php
                    $sync_url = wp_nonce_url(
                        admin_url('admin-post.php?action=polvor_sync_shortcodes'),
                        'polvor_sync_shortcodes'
                    );
                    ?>
                    <p><a href="<?php echo esc_url($sync_url); ?>" class="button button-secondary">Sincronizar shortcodes em posts existentes</a></p>
                </div>

                <div class="polvor-section">
                    <h2>Banners ativos</h2>
                    <div class="polvor-active-list">
                        <?php if (empty($active_banners)) : ?>
                            <div class="polvor-empty">Nenhum banner ativo cadastrado.</div>
                        <?php else : ?>
                            <ul class="polvor-active-items">
                                <?php foreach ($active_banners as $banner_item) : ?>
                                    <?php
                                    $banner_index = isset($banner_item['index']) ? (int) $banner_item['index'] : -1;
                                    $active_banner = isset($banner_item['banner']) ? $banner_item['banner'] : array();
                                    $pos_label = isset($this->positions[$active_banner['position']]) ? $this->positions[$active_banner['position']] : 'Inicio';
                                    $post_ids = isset($active_banner['posts']) && is_array($active_banner['posts']) ? $active_banner['posts'] : array();
                                    $category_ids = isset($active_banner['categories']) && is_array($active_banner['categories']) ? $active_banner['categories'] : array();
                                    $post_label = empty($post_ids) ? 'Todos os posts' : sprintf('Posts (%d)', count($post_ids));
                                    $category_label = empty($category_ids) ? 'Todas as categorias' : sprintf('Categorias (%d)', count($category_ids));
                                    ?>
                                    <li>
                                        <div class="polvor-active-row">
                                            <div class="polvor-active-media">
                                                <?php if (!empty($active_banner['image'])) : ?>
                                                    <img src="<?php echo esc_url($active_banner['image']); ?>" alt="" />
                                                <?php endif; ?>
                                            </div>
                                            <div class="polvor-active-info">
                                                <div class="polvor-active-title"><?php echo esc_html($pos_label); ?></div>
                                                <div class="polvor-active-meta"><?php echo esc_html($post_label); ?> | <?php echo esc_html($category_label); ?></div>
                                                <button type="button" class="button-link polvor-active-edit" data-banner-index="<?php echo esc_attr($banner_index); ?>">Editar banner</button>
                                            </div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="polvor-section">
                    <h2>Cadastrar banners</h2>
                    <div class="polvor-banners-toolbar">
                        <div class="polvor-banners-toolbar-grid">
                            <label>
                                Buscar
                                <input type="search" class="polvor-banner-search" placeholder="Buscar por URL, post ou categoria..." />
                            </label>
                            <label>
                                Status
                                <select class="polvor-banner-status-filter">
                                    <option value="all">Todos</option>
                                    <option value="active">Ativos</option>
                                    <option value="inactive">Inativos</option>
                                </select>
                            </label>
                            <label>
                                Posicao
                                <select class="polvor-banner-position-filter">
                                    <option value="all">Todas</option>
                                    <?php foreach ($this->positions as $key => $label) : ?>
                                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <div class="polvor-banner-bulk-actions">
                                <button type="button" class="button button-secondary polvor-expand-visible">Expandir visiveis</button>
                                <button type="button" class="button button-secondary polvor-collapse-visible">Recolher visiveis</button>
                            </div>
                        </div>
                        <p class="polvor-banner-results" aria-live="polite"></p>
                    </div>
                    <div class="polvor-banner-list" data-next-index="<?php echo esc_attr($next_index); ?>">
                        <?php foreach ($banners as $index => $banner) : ?>
                            <?php $this->render_banner_card($index, $banner, $posts, $categories); ?>
                        <?php endforeach; ?>

                        <?php $this->render_banner_card('__INDEX__', array(), $posts, $categories, true); ?>
                    </div>

                    <div class="polvor-actions">
                        <button type="button" class="button button-secondary polvor-banner-add">Adicionar banner</button>
                    </div>
                </div>

                <?php submit_button('Salvar'); ?>
            </form>
        </div>
        <?php
    }

    private function render_banner_card($index, $banner, $posts, $categories, $is_template = false) {
        $enabled = isset($banner['enabled']) ? (int) $banner['enabled'] : 0;
        $image = isset($banner['image']) ? $banner['image'] : '';
        $link = isset($banner['link']) ? $banner['link'] : '';
        $position = isset($banner['position']) ? $banner['position'] : 'inicio';
        $post_ids = isset($banner['posts']) && is_array($banner['posts']) ? $banner['posts'] : array();
        $category_ids = isset($banner['categories']) && is_array($banner['categories']) ? $banner['categories'] : array();

        $field_prefix = sprintf('polvor_wp_posts_settings[banners][%s]', $index);
        $card_classes = 'polvor-banner-card';
        if ($is_template) {
            $card_classes .= ' polvor-banner-template';
        }
        ?>
        <div class="<?php echo esc_attr($card_classes); ?>" <?php echo $is_template ? 'data-template="true" style="display:none"' : 'data-template="false" data-banner-index="' . esc_attr($index) . '"'; ?>>
            <div class="polvor-card-head">
                <h2>Banner</h2>
                <div class="polvor-card-head-actions">
                    <button type="button" class="button-link polvor-banner-toggle" aria-expanded="true">Recolher</button>
                    <button type="button" class="button-link-delete polvor-banner-remove">Remover</button>
                </div>
            </div>
            <div class="polvor-card-summary" aria-live="polite">
                <span class="polvor-summary-status">Inativo</span>
                <span class="polvor-summary-sep">|</span>
                <span class="polvor-summary-position">Inicio</span>
                <span class="polvor-summary-sep">|</span>
                <span class="polvor-summary-posts">Todos os posts</span>
                <span class="polvor-summary-sep">|</span>
                <span class="polvor-summary-categories">Todas as categorias</span>
            </div>
            <div class="polvor-banner-fields">
                <div class="polvor-main-grid">
                    <div class="polvor-main-col">
                        <label class="polvor-inline">
                            <input type="checkbox" class="polvor-enabled-checkbox" name="<?php echo esc_attr($field_prefix); ?>[enabled]" value="1" <?php checked($enabled, 1); ?> />
                            Ativo
                        </label>

                        <label>
                            Posicao do shortcode
                            <select name="<?php echo esc_attr($field_prefix); ?>[position]" class="widefat polvor-position-select">
                                <?php foreach ($this->positions as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($position, $key); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Link ao clicar
                            <input type="url" class="widefat" name="<?php echo esc_attr($field_prefix); ?>[link]" value="<?php echo esc_attr($link); ?>" placeholder="https://" />
                        </label>
                    </div>

                    <div class="polvor-main-col">
                        <div class="polvor-banner-image">
                            <label>Imagem</label>
                            <input type="text" class="polvor-banner-image-url" name="<?php echo esc_attr($field_prefix); ?>[image]" value="<?php echo esc_attr($image); ?>" placeholder="URL da imagem" />
                            <button type="button" class="button polvor-banner-upload">Selecionar imagem</button>
                            <?php if (!empty($image)) : ?>
                                <div class="polvor-banner-preview"><img src="<?php echo esc_url($image); ?>" alt="" /></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="polvor-select-grid">
                    <div class="polvor-select-panel">
                        <div class="polvor-select-header">
                            <div class="polvor-select-title">Posts (ate 200 mais recentes)</div>
                            <div class="polvor-list-actions">
                                <button type="button" class="button-link polvor-select-all">Todos</button>
                                <button type="button" class="button-link polvor-select-none">Limpar</button>
                            </div>
                        </div>
                        <input type="search" class="polvor-filter-input" placeholder="Filtrar posts..." />
                        <div class="polvor-checkbox-list">
                            <?php foreach ($posts as $post) : ?>
                                <?php $post_title = $post->post_title ? $post->post_title : '(sem titulo)'; ?>
                                <label class="polvor-checkbox">
                                    <input type="checkbox" class="polvor-post-checkbox" name="<?php echo esc_attr($field_prefix); ?>[posts][]" value="<?php echo esc_attr($post->ID); ?>" <?php echo in_array($post->ID, $post_ids, true) ? 'checked' : ''; ?> />
                                    <span class="polvor-checkbox-label"><?php echo esc_html($post_title); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="polvor-select-panel">
                        <div class="polvor-select-header">
                            <div class="polvor-select-title">Categorias</div>
                            <div class="polvor-list-actions">
                                <button type="button" class="button-link polvor-select-all">Todos</button>
                                <button type="button" class="button-link polvor-select-none">Limpar</button>
                            </div>
                        </div>
                        <input type="search" class="polvor-filter-input" placeholder="Filtrar categorias..." />
                        <div class="polvor-checkbox-list">
                            <?php foreach ($categories as $category) : ?>
                                <label class="polvor-checkbox">
                                    <input type="checkbox" class="polvor-category-checkbox" name="<?php echo esc_attr($field_prefix); ?>[categories][]" value="<?php echo esc_attr($category->term_id); ?>" <?php echo in_array($category->term_id, $category_ids, true) ? 'checked' : ''; ?> />
                                    <span class="polvor-checkbox-label"><?php echo esc_html($category->name); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="polvor-target-preview">
                    <div><strong>Posts:</strong> <span class="polvor-target-posts">Todos os posts</span></div>
                    <div><strong>Categorias:</strong> <span class="polvor-target-categories">Todas as categorias</span></div>
                </div>
            </div>
        </div>
        <?php
    }

    public function sanitize_settings($input) {
        $output = array(
            'persist_shortcodes' => 1,
            'banners' => array(),
        );
        if (!is_array($input)) {
            return $output;
        }

        $output['persist_shortcodes'] = !empty($input['persist_shortcodes']) ? 1 : 0;

        if (empty($input['banners']) || !is_array($input['banners'])) {
            return $output;
        }

        foreach ($input['banners'] as $banner) {
            if (!is_array($banner)) {
                continue;
            }

            $position = isset($banner['position']) ? $banner['position'] : 'inicio';
            if (!array_key_exists($position, $this->positions)) {
                $position = 'inicio';
            }

            $posts = array();
            if (isset($banner['posts']) && is_array($banner['posts'])) {
                $posts = array_values(array_filter(array_map('absint', $banner['posts'])));
            }

            $categories = array();
            if (isset($banner['categories']) && is_array($banner['categories'])) {
                $categories = array_values(array_filter(array_map('absint', $banner['categories'])));
            }

            $output['banners'][] = array(
                'enabled' => !empty($banner['enabled']) ? 1 : 0,
                'image' => isset($banner['image']) ? esc_url_raw($banner['image']) : '',
                'link' => isset($banner['link']) ? esc_url_raw($banner['link']) : '',
                'position' => $position,
                'posts' => $posts,
                'categories' => $categories,
            );
        }

        return $output;
    }

    public function shortcode_inicio($atts) {
        return $this->render_shortcode('inicio');
    }

    public function shortcode_meio($atts) {
        return $this->render_shortcode('meio');
    }

    public function shortcode_fim($atts) {
        return $this->render_shortcode('fim');
    }

    private function render_shortcode($position) {
        if (!is_singular('post')) {
            return '';
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return '';
        }

        return $this->get_banner_markup_for_post($post_id, $position);
    }

    private function get_banner_markup_for_post($post_id, $position) {
        $banner = $this->get_banner_for_post($post_id, $position);
        if (empty($banner) || empty($banner['enabled']) || empty($banner['image'])) {
            return '';
        }

        $img = sprintf('<img src="%s" alt="" />', esc_url($banner['image']));
        if (!empty($banner['link'])) {
            $img = sprintf('<a href="%s" class="polvor-banner-link">%s</a>', esc_url($banner['link']), $img);
        }

        return sprintf(
            '<div class="polvor-banner polvor-banner-%s">%s</div>',
            esc_attr($position),
            $img
        );
    }

    private function insert_banners_relative_to_h2($content, $inicio_markup, $meio_markup, $fim_markup) {
        if ($inicio_markup === '' && $meio_markup === '' && $fim_markup === '') {
            return $content;
        }

        $matches = array();
        preg_match_all('/<h2\b[^>]*>/i', $content, $matches, PREG_OFFSET_CAPTURE);
        $h2_matches = isset($matches[0]) ? $matches[0] : array();

        if (empty($h2_matches)) {
            return $this->fallback_insert_without_h2($content, $inicio_markup, $meio_markup, $fim_markup);
        }

        $h2_count = count($h2_matches);
        $target_map = array();
        if ($inicio_markup !== '') {
            $target_map[0][] = $inicio_markup;
        }
        if ($meio_markup !== '') {
            $middle_index = (int) floor($h2_count / 2);
            $target_map[$middle_index][] = $meio_markup;
        }
        if ($fim_markup !== '') {
            $target_map[$h2_count - 1][] = $fim_markup;
        }

        $inserts = array();
        foreach ($target_map as $h2_index => $markups) {
            if (!isset($h2_matches[$h2_index][1])) {
                continue;
            }
            $offset = (int) $h2_matches[$h2_index][1];
            $inserts[$offset] = implode('', $markups);
        }

        if (empty($inserts)) {
            return $content;
        }

        krsort($inserts, SORT_NUMERIC);
        foreach ($inserts as $offset => $markup) {
            $content = substr_replace($content, $markup, $offset, 0);
        }

        return $content;
    }

    private function fallback_insert_without_h2($content, $inicio_markup, $meio_markup, $fim_markup) {
        if ($inicio_markup !== '') {
            $content = $inicio_markup . $content;
        }

        if ($meio_markup !== '') {
            if (strpos($content, '</p>') !== false) {
                $paragraphs = explode('</p>', $content);
                $paragraph_count = count($paragraphs);

                if ($paragraph_count > 1) {
                    $insert_at = (int) ceil($paragraph_count / 2);
                    $output = '';

                    foreach ($paragraphs as $index => $paragraph) {
                        if ($paragraph === '') {
                            continue;
                        }

                        $output .= $paragraph . '</p>';
                        if ($index + 1 === $insert_at) {
                            $output .= $meio_markup;
                        }
                    }

                    $content = $output;
                } else {
                    $content .= $meio_markup;
                }
            } else {
                $content .= $meio_markup;
            }
        }

        if ($fim_markup !== '') {
            $content .= $fim_markup;
        }

        return $content;
    }

    private function is_persist_shortcodes_enabled() {
        $settings = $this->get_settings();

        return !empty($settings['persist_shortcodes']);
    }

    private function get_banner_for_post($post_id, $position) {
        $cache_key = $post_id . ':' . $position;
        if (array_key_exists($cache_key, $this->banner_cache)) {
            return $this->banner_cache[$cache_key];
        }

        $settings = $this->get_settings();
        if (empty($settings['banners']) || !is_array($settings['banners'])) {
            $this->banner_cache[$cache_key] = array();
            return array();
        }

        $post_categories = null;

        foreach ($settings['banners'] as $banner) {
            if (empty($banner['enabled']) || empty($banner['image'])) {
                continue;
            }
            if (empty($banner['position']) || $banner['position'] !== $position) {
                continue;
            }

            $banner_posts = isset($banner['posts']) && is_array($banner['posts']) ? $banner['posts'] : array();
            $banner_categories = isset($banner['categories']) && is_array($banner['categories']) ? $banner['categories'] : array();

            if (empty($banner_posts) && empty($banner_categories)) {
                $this->banner_cache[$cache_key] = $banner;
                return $banner;
            }

            if (!empty($banner_posts) && in_array($post_id, $banner_posts, true)) {
                $this->banner_cache[$cache_key] = $banner;
                return $banner;
            }

            if (!empty($banner_categories)) {
                if ($post_categories === null) {
                    $post_categories = $this->get_post_categories($post_id);
                }
            }

            if (!empty($banner_categories) && !empty($post_categories) && array_intersect($banner_categories, $post_categories)) {
                $this->banner_cache[$cache_key] = $banner;
                return $banner;
            }
        }

        $this->banner_cache[$cache_key] = array();
        return array();
    }

    private function get_settings() {
        if ($this->settings_cache !== null) {
            return $this->settings_cache;
        }

        $settings = get_option(self::OPTION_SETTINGS, array(
            'persist_shortcodes' => 1,
            'banners' => array(),
        ));

        if (!is_array($settings)) {
            $settings = array(
                'auto_insert' => 1,
                'banners' => array(),
            );
        }

        if (!isset($settings['banners']) || !is_array($settings['banners'])) {
            $settings['banners'] = array();
        }

        $settings['persist_shortcodes'] = !empty($settings['persist_shortcodes']) ? 1 : 0;
        $this->settings_cache = $settings;

        return $this->settings_cache;
    }

    private function get_post_categories($post_id) {
        if (array_key_exists($post_id, $this->post_categories_cache)) {
            return $this->post_categories_cache[$post_id];
        }

        $post_categories = wp_get_post_terms($post_id, 'category', array('fields' => 'ids'));
        if (is_wp_error($post_categories) || !is_array($post_categories)) {
            $post_categories = array();
        }

        $this->post_categories_cache[$post_id] = $post_categories;

        return $this->post_categories_cache[$post_id];
    }

    public function optimize_settings_autoload() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $flag_option = 'polvor_wp_posts_autoload_optimized';
        if (get_option($flag_option)) {
            return;
        }

        $settings = get_option(self::OPTION_SETTINGS, null);
        if ($settings !== null) {
            update_option(self::OPTION_SETTINGS, $settings, false);
        }

        update_option($flag_option, 1, false);
    }

    public function sync_shortcodes_on_post_save($post_id, $post, $update) {
        if (!$this->is_persist_shortcodes_enabled()) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }
        if (!($post instanceof WP_Post) || $post->post_type !== 'post') {
            return;
        }
        if (in_array($post->post_status, array('auto-draft', 'trash', 'inherit'), true)) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $updated_content = $this->insert_missing_shortcode_tokens($post->post_content);
        if ($updated_content === $post->post_content) {
            return;
        }

        remove_action('save_post_post', array($this, 'sync_shortcodes_on_post_save'), 20);
        wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $updated_content,
        ));
        add_action('save_post_post', array($this, 'sync_shortcodes_on_post_save'), 20, 3);
    }

    public function handle_sync_shortcodes_request() {
        if (!current_user_can('manage_options')) {
            wp_die('Permissao negada.');
        }

        check_admin_referer('polvor_sync_shortcodes');

        $post_ids = get_posts(array(
            'post_type' => 'post',
            'post_status' => array('publish', 'future', 'draft', 'pending', 'private'),
            'fields' => 'ids',
            'posts_per_page' => -1,
            'no_found_rows' => true,
            'suppress_filters' => true,
        ));

        $updated_count = 0;
        remove_action('save_post_post', array($this, 'sync_shortcodes_on_post_save'), 20);

        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post instanceof WP_Post) {
                continue;
            }

            $updated_content = $this->insert_missing_shortcode_tokens($post->post_content);
            if ($updated_content === $post->post_content) {
                continue;
            }

            wp_update_post(array(
                'ID' => $post_id,
                'post_content' => $updated_content,
            ));
            $updated_count++;
        }

        add_action('save_post_post', array($this, 'sync_shortcodes_on_post_save'), 20, 3);

        $redirect_url = add_query_arg(
            array(
                'page' => 'polvor-wp-posts',
                'polvor_synced' => $updated_count,
            ),
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    private function insert_missing_shortcode_tokens($content) {
        $inicio_token = has_shortcode($content, 'banner_inicio') ? '' : '[banner_inicio]';
        $meio_token = has_shortcode($content, 'banner_meio') ? '' : '[banner_meio]';
        $fim_token = has_shortcode($content, 'banner_fim') ? '' : '[banner_fim]';

        return $this->insert_banners_relative_to_h2($content, $inicio_token, $meio_token, $fim_token);
    }
}

new Polvor_Banner_Manager();
