<?php

/**
 * Data Intefrace for embed data
 *
 *
 * @since      5.4.0
 * @package    Podlove_Web_Player
 * @subpackage Podlove_Web_Player/includes
 * @author     Alexander Heimbuch <github@heimbu.ch>
 */
class Podlove_Web_Player_Embed_Data
{
    /**
     * The ID of this plugin.

     * @since    5.4.0
     * @access   private
     * @var      string    $plugin_name    The ID of this plugin.
     */
    private $plugin_name;

    /**
     * Plugin options
     * @since    5.4.0
     * @access   private
     * @param    array    $options       The plugin options.
     */
    private $options;

    /**
     * Routes
     * @since    5.4.0
     * @access   private
     * @param    array    $routes       Embed Api Routes.
     */
    private $routes;

    /**
     * Initialize the class and set its properties.
     *
     * @since    5.4.0
     * @param      string    $plugin_name       The name of this plugin.
     * @param      string    $version           The version of this plugin.
     */
    public function __construct($plugin_name, $routes)
    {
        $this->plugin_name = $plugin_name;
        $this->routes = $routes;
        $this->options = new Podlove_Web_Player_Options($plugin_name);
    }

    public function get_source_post($postId, $source, $renderingShortcode = false)
    {
        // Never let get_post() fall back to the current global post for an empty ID.
        if (!is_int($postId) && !is_string($postId)) {
            return $this->source_not_found();
        }

        $normalizedId = ltrim((string) $postId, '0');
        $id = (int) $normalizedId;
        if ($id <= 0 || (string) $id !== $normalizedId) {
            return $this->source_not_found();
        }

        $post = get_post($id);
        if (!$post || !is_post_type_viewable($post->post_type)
            || ('publisher' === $source && 'podcast' !== $post->post_type)
            || 'inherit' === $post->post_status) {
            return $this->source_not_found();
        }

        if (!$this->is_publicly_viewable($post) && !current_user_can('read_post', $post->ID)) {
            return $this->source_not_found();
        }

        // Only a shortcode on the source page can use the post password cookie.
        $canUsePasswordCookie = $renderingShortcode && is_singular() && !is_feed()
            && get_queried_object_id() === $post->ID;
        if (((!$canUsePasswordCookie && !empty($post->post_password)) || post_password_required($post))
            && !current_user_can('edit_post', $post->ID)) {
            return $this->source_not_found();
        }

        return $post;
    }

    private function is_publicly_viewable($post)
    {
        return 'publish' === $post->post_status && is_post_publicly_viewable($post);
    }

    private function source_not_found()
    {
        return new WP_Error('podlove_web_player_source_not_found', __('Player source not found.', 'podlove-web-player'), array('status' => 404));
    }

    // Episode Data
    public function episode($publisherId, $renderingShortcode = false)
    {
        $post = $this->get_source_post($publisherId, 'publisher', $renderingShortcode);
        if (is_wp_error($post)) {
            return $post;
        }

        $episode = \podlove_pwp5_attributes(array('post_id' => $post->ID));
        return empty($episode) ? $this->source_not_found() : $episode;
    }

    public function post($postId, $renderingShortcode = false)
    {
        $post = $this->get_source_post($postId, 'post', $renderingShortcode);
        if (is_wp_error($post)) {
            return $post;
        }

        $customFields = get_post_custom($post->ID);
        $enclosureValue = $customFields['enclosure'][0] ?? '';
        if (!is_string($enclosureValue)) {
            return $this->source_not_found();
        }

        $enclosure = explode("\n", $enclosureValue);
        $url = trim($enclosure[0]);
        if ('' === $url) {
            return $this->source_not_found();
        }

        $chapters = json_decode($customFields['chapters'][0] ?? '[]');
        $transcripts = json_decode($customFields['transcripts'][0] ?? '[]');
        $fileSize = $enclosure[1] ?? null;
        $mimeType = $enclosure[2] ?? '';
        $duration = json_decode($enclosure[3] ?? '{}', true);

        return array(
            'title' => $post->post_title,
            'duration' => $duration['duration'] ?? null,
            'link' => get_permalink($post),
            'poster' => get_the_post_thumbnail_url($post),
            'audio' => array(
                array(
                    'mimeType' => $mimeType,
                    'url' => $url,
                    'size' => $fileSize,
                    'title' => strtoupper($mimeType),
                ),
            ),
            'chapters' => $chapters ? $chapters : array(),
            'show' => array(
                'title' => get_bloginfo('name'),
                'subtitle' => get_bloginfo('description'),
                'link' => get_bloginfo('url'),
            ),
            'transcripts' => $transcripts ? $transcripts : array(),
        );
    }

    // Configuration
    public function config($configId, $themeId)
    {
        $options = $this->options->read();

        if (!isset($options['configs'][$configId])) {
          $config = $options['configs']['default'];
        } else {
          $config = $options['configs'][$configId];
        }

        $config['version'] = 5;

        $theme = array(
            'theme' => $options['themes'][$themeId],
        );

        $sources = $options['settings']['source']['items'];
        $selected = $options['settings']['source']['selected'];
        $relatedEpisodes = $config['related-episodes'];

        $share = array(
            'base' => $sources[$selected],
        );

        if (!is_null($config['share']['outlet'])) {
            $config['share']['outlet'] = $sources[$selected] . 'share.html';
        }

        // Disable subscribe when no clients are available
        $availableClients = $config['subscribe-button']['clients'];

        if (!is_array($availableClients)) {
          $availableClients = [];
        }

        $config['subscribe-button'] = count($availableClients) > 0 ? $config['subscribe-button'] : null;

        switch ($relatedEpisodes['source']) {
            case 'podcast':
                $config['playlist'] = $this->routes['podcast'];
                break;
            case 'show':
                $config['playlist'] = $this->routes['show'] . '/' . $relatedEpisodes['value'];
                break;
        }

        return array_merge($config, $theme, $share);
    }

    // Related Episodes
    public function show($slug)
    {
        $show = new WP_Query(array(
            'post_type' => 'podcast',
            'post_status' => 'publish',
            'tax_query' => array(
                array(
                    'taxonomy' => 'shows',
                    'field' => 'slug',
                    'terms' => $slug,
                ),
            ),
        ));

        return $this->public_episode_list($show->get_posts());
    }

    public function podcast()
    {
        $podcast = new WP_Query(array(
            'post_type' => 'podcast',
            'orderby' => array('post_date' => 'DESC'),
            'post_status' => 'publish',
            'posts_per_page' => 25,
        )
        );

        return $this->public_episode_list($podcast->get_posts());
    }

    private function public_episode_list($posts)
    {
        $result = array();

        foreach ($posts as $post) {
            if (!$this->is_publicly_viewable($post) || !empty($post->post_password) || post_password_required($post)) {
                continue;
            }

            $episode = $this->episode($post->ID);
            if (is_wp_error($episode)) {
                continue;
            }

            $result[] = array(
                'title' => $episode['title'],
                'episode' => $post->ID,
                'config' => $this->routes['publisher'] . '/' . $post->ID,
                'duration' => $episode['duration'],
            );
        }

        return $result;
    }
}
