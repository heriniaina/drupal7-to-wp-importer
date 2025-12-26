<?php
/**
 * Plugin Name: Drupal 7 to WordPress Importer
 * Description: Imports Drupal 7 content and maps content types to WordPress categories.
 * Version: 1.0.0
 */

/**
 * data sample
 * {"nodes":[{"node":{"title":"Message de No\u00ebl - Soeur Ana Mar\u00eda Alcalde, Sup\u00e9rieure g\u00e9n\u00e9rale ",
 * "body":"\nQue ce No\u00ebl, avec le Jubil\u00e9 co.\nC\u2019est cela qui nous tient ensemble\u00a0!\nC\u2019est le moment de recueillir la s\u00e8ve qui nous irrigue et se r\u00e9pand.\nR\u00e9coltons et partageons les fruits de la vie\u00a0!!\nPour tant de fid\u00e9lit\u00e9, pour l\u2019amour partag\u00e9,\u00a0 \nMerci, Dieu Merci\u00a0! \n\u00a0\nSoeur Th\u00e9r\u00e8se SEGRETAIN\nFrance\n",
 * "date":"06/14/2025 - 18:15",
 * "nid":"13048",
 * "Published status":"Oui",
 * "type":"News"}}],
 * "pager":{"pages":80,"page":0,"count":794,"limit":10}}
 */

if (!defined('ABSPATH')) exit;

class Drupal7_To_WP_Importer {

    private $endpoint = 'https://saintefamillebordeaux.org/v2/wp-export';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
    }

    public function menu() {
        add_menu_page(
            'Drupal 7 Importer',
            'Drupal 7 Importer',
            'manage_options',
            'drupal7-importer',
            [$this, 'page'],
            'dashicons-database-import'
        );
    }

    public function page() {
        if(isset($_POST['clean'])) {
            $this->clean();

        } elseif (isset($_POST['import'])) {
            $this->import();
        }
        ?>
        <div class="wrap">
            <h1>Drupal 7 Import</h1>
            <form method="post">
                <p>Imports Drupal 7 nodes and converts content types to categories.</p>
                <?php wp_nonce_field('d7_import_action', 'd7_import_nonce'); ?>
                <button class="button button-primary" name="clean">Remove all Contents</button>
                <button class="button button-primary" name="import">Import Content</button>
            </form>
        </div>
        <?php
    }

    /**
     * clean: remove all contents from the site before importing
     */

    private function clean() {
        if (!isset($_POST['d7_import_nonce']) || !wp_verify_nonce($_POST['d7_import_nonce'], 'd7_import_action')) {
            $this->notice('Security check failed.', 'error');
            return;
        }

        set_time_limit(0);

        $posts = get_posts([
            'post_type'      => 'post',
            'meta_key'       => '_drupal_nid',
            'posts_per_page' => -1,
            'post_status'    => 'any',
            'fields'         => 'ids'
        ]);

        $count = 0;
        foreach ($posts as $post_id) {
            wp_delete_post($post_id, true);
            $count++;
        }

        $this->notice("Deleted $count imported posts.");
    }


    private function import() {
        if (!isset($_POST['d7_import_nonce']) || !wp_verify_nonce($_POST['d7_import_nonce'], 'd7_import_action')) {
            $this->notice('Security check failed.', 'error');
            return;
        }

        set_time_limit(0); // Prevent timeout for large imports

        $page = 0;
        $imported_count = 0;
        $has_more = true;

        while ($has_more) {
            $url = add_query_arg('page', $page, $this->endpoint);
            $response = wp_remote_get($url, ['timeout' => 30]);

            if (is_wp_error($response)) {
                $this->notice('Failed to fetch Drupal data on page ' . $page, 'error');
                break;
            }

            $result = json_decode(wp_remote_retrieve_body($response), true);

            if (!$result || !isset($result['nodes'])) {
                $this->notice('Invalid JSON from Drupal on page ' . $page, 'error');
                break;
            }
            
            $nodes = $result['nodes'];
            
            if (empty($nodes)) {
                $has_more = false;
                break;
            }

            foreach ($nodes as $node) {
                if ($this->import_node($node['node'])) {
                    $imported_count++;
                }
            }

            // Check pager to see if we need to continue
            if (isset($result['pager']['pages']) && $page < ($result['pager']['pages'] - 1)) {
                $page++;
            } else {
                $has_more = false;
            }
        }

        $this->notice("Import completed. Imported $imported_count items.");
    }

    private function import_node($node) {
        $title = $node['title'] ?? '';
        $body  = $node['body'] ?? '';
        $type  = $node['type'] ?? '';
        $date_raw = $node['date'] ?? '';
		
        if (!$title || !$type) return false;
		
        // Prevent duplicates using Drupal nid
        $nid = $node['nid'];
        if ($this->already_imported($nid)) return false;

        // Create category from content type
        $term = term_exists($type, 'category');
        if (!$term) {
            $term = wp_insert_term(ucfirst($type), 'category');
        }
        
        if (is_wp_error($term)) return false;

        $post_date = current_time('mysql');
        if ($date_raw) {
            $dt = DateTime::createFromFormat('m/d/Y - H:i', $date_raw);
            if ($dt) {
                $post_date = $dt->format('Y-m-d H:i:s');
            }
        }

        $post_id = wp_insert_post([
            'post_title'   => wp_strip_all_tags($title),
            'post_content' => wp_kses_post($body),
            'post_status'  => 'publish',
            'post_type'    => 'post',
            'post_date'    => $post_date
        ]);

        if (!is_wp_error($post_id)) {
            wp_set_post_categories($post_id, [$term['term_id']]);
            update_post_meta($post_id, '_drupal_nid', $nid);
            return true;
        }
        return false;
    }

    private function already_imported($nid) {
        $posts = get_posts([
            'meta_key'   => '_drupal_nid',
            'meta_value' => $nid,
            'post_type'  => 'post'
        ]);
        return !empty($posts);
    }

    private function notice($msg, $type = 'updated') {
        echo "<div class='$type notice'><p>$msg</p></div>";
    }
}

new Drupal7_To_WP_Importer();
