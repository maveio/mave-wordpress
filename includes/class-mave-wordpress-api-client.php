<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Mave_WordPress_Api_Client
{
    private $settings;

    public function __construct($settings = null)
    {
        $this->settings = is_array($settings) ? $settings : Mave_WordPress::settings();
    }

    public function list_videos($params = array())
    {
        $params = wp_parse_args($params, array(
            'show_collections' => 'true',
            'per_page' => 100,
            'page' => 1,
        ));

        return $this->request('GET', '/videos', null, $params);
    }

    public function library_page($params)
    {
        $page = $params['page'];
        $per_page = $params['per_page'];
        if ($page > intdiv(PHP_INT_MAX, $per_page)) {
            return new WP_Error('mave_invalid_page', __('Invalid library page.', 'mave-video'), array('status' => 400));
        }

        $scope = array_intersect_key($params, array('collection' => true, 'archived' => true));
        $folders = $this->request('GET', '/collections', null, $scope + array('page' => $page, 'per_page' => $per_page));
        if (is_wp_error($folders)) {
            // Older Mave installations may only support the combined /videos endpoint.
            $error_data = $folders->get_error_data();
            return 404 === ($error_data['status'] ?? null) ? $this->list_videos($params) : $folders;
        }

        if (!isset($folders['total_items'])) {
            return $this->list_videos($params);
        }

        $folder_count = (int) $folders['total_items'];
        $offset = ($page - 1) * $per_page;
        $items = $offset < $folder_count ? ($folders['data'] ?? array()) : array();
        $remaining = $per_page - count($items);
        $video_offset = max(0, $offset - $folder_count);
        $video_page = intdiv($video_offset, $per_page) + 1;
        $video_skip = $video_offset % $per_page;
        $video_query = $scope + array_intersect_key($params, array('uploaded' => true)) + array('show_collections' => 'false');

        // Pages containing only folders still need the video total for the pager.
        $videos = $this->list_videos($video_query + array(
            'page' => $remaining > 0 ? $video_page : 1,
            'per_page' => $remaining > 0 ? $per_page : 1,
        ));
        if (is_wp_error($videos)) {
            return $videos;
        }
        if (!isset($videos['total_items'])) {
            return $this->list_videos($params);
        }

        $video_count = (int) $videos['total_items'];
        if ($remaining > 0) {
            $items = array_merge($items, array_slice($videos['data'] ?? array(), $video_skip, $remaining));
            $needed = $per_page - count($items);
            if ($needed > 0 && $video_skip > 0 && $video_page * $per_page < $video_count) {
                $next = $this->list_videos($video_query + array('page' => $video_page + 1, 'per_page' => $per_page));
                if (is_wp_error($next)) {
                    return $next;
                }
                $items = array_merge($items, array_slice($next['data'] ?? array(), 0, $needed));
            }
        }

        $total = $folder_count + $video_count;
        return array_merge($videos, array(
            'data' => $items,
            'total_items' => $total,
            'total_pages' => (int) ceil($total / $per_page),
            'current_page' => $page,
            'has_more' => $offset + $per_page < $total,
        ));
    }

    public function discover_upload_subject()
    {
        $response = $this->list_videos(array(
            'show_collections' => 'true',
            'per_page' => 1,
            'page' => 1,
            'archived' => 'false',
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        if (!empty($response['space_id'])) {
            return sanitize_text_field($response['space_id']);
        }

        // Backwards compatibility for Mave API versions that predate space_id
        // on list responses. This fallback cannot discover an empty space.
        $items = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();

        foreach ($items as $item) {
            if (empty($item['id'])) {
                continue;
            }

            $space_hash = Mave_WordPress::space_hash_from_embed_id($item['id']);

            if ('' !== $space_hash) {
                return $space_hash;
            }
        }

        return new WP_Error(
            'mave_missing_upload_subject',
            __('Could not identify the Mave space for uploads. Set an upload target in Mave settings.', 'mave-video'),
            array('status' => 400)
        );
    }

    public function request($method, $path, $body = null, $query = array())
    {
        $api_key = trim((string) $this->settings['api_key']);

        if ('' === $api_key) {
            return new WP_Error(
                'mave_missing_api_key',
                __('Mave API key is not configured.', 'mave-video'),
                array('status' => 400)
            );
        }

        $url = trailingslashit(rtrim($this->settings['api_endpoint'], '/')) . ltrim($path, '/');

        if (!empty($query)) {
            $url = add_query_arg($query, $url);
        }

        $args = array(
            'method' => strtoupper($method),
            'timeout' => 20,
            'headers' => array(
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
        );

        if (null !== $body) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw_body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);

        if ($status < 200 || $status >= 300) {
            $message = __('Mave API request failed.', 'mave-video');

            if (is_array($decoded) && !empty($decoded['error'])) {
                $message = sanitize_text_field($decoded['error']);
            }

            return new WP_Error(
                'mave_api_error',
                $message,
                array(
                    'status' => $status,
                    'response' => is_array($decoded) ? $decoded : null,
                )
            );
        }

        if (is_array($decoded)) {
            return $decoded;
        }

        return array();
    }
}
