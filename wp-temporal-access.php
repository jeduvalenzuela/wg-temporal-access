<?php
/*
Plugin Name: GW Temporal Access
Description: Genera accesos temporales de 1 hora tras una compra en WooCommerce. Consulta directa a DB.
Version: 2.1.0
Author: Tu Nombre
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GW_Temporal_Access {

    const META_TOKEN   = '_gw_temporal_token';
    const DELIVERY_URL = 'https://oficinadeturismovirtual.com/prueba/';

    public function __construct() {
        add_action( 'woocommerce_order_status_completed', [ $this, 'generate_token_for_order' ], 10, 1 );
        add_action( 'woocommerce_thankyou', [ $this, 'show_access_on_thankyou_page' ], 20, 1 );
        add_action( 'woocommerce_email_after_order_table', [ $this, 'show_access_in_email' ], 20, 4 );
        add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
    }

    /**
     * Generate a token and store the full JSON payload in the order's postmeta.
     */
    public function generate_token_for_order( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $existing = get_post_meta( $order_id, self::META_TOKEN, true );
        if ( ! empty( $existing ) ) {
            return;
        }

        $duration_seconds = HOUR_IN_SECONDS;
        $token            = wp_generate_password( 32, false, false );
        $expiry           = time() + $duration_seconds;
        $now              = time();

        $data = [
            'order_id' => $order_id,
            'token'    => $token,
            'expira'   => $expiry,
            'creado'   => $now,
            'email'    => $order->get_billing_email(),
            'estado'   => $order->get_status(),
        ];

        update_post_meta( $order_id, self::META_TOKEN, wp_json_encode( $data ) );
    }

    /**
     * Return access information parsed from the stored JSON postmeta for the order.
     */
    public static function get_access_data( $order_id ) {
        $json = get_post_meta( $order_id, self::META_TOKEN, true );
        if ( empty( $json ) ) {
            return false;
        }

        $data = json_decode( $json, true );
        if ( empty( $data ) || ! is_array( $data ) || empty( $data['token'] ) ) {
            return false;
        }

        $token  = $data['token'];
        $expiry = isset( $data['expira'] ) ? (int) $data['expira'] : 0;

        $url_with_token = add_query_arg( [ 'token' => $token ], self::DELIVERY_URL );

        return [
            'token'          => $token,
            'expiry'         => $expiry,
            'url_with_token' => $url_with_token,
            'raw'            => $data,
        ];
    }

    /**
     * Output the access link on the WooCommerce thank-you (order received) page.
     */
    public function show_access_on_thankyou_page( $order_id ) {
        if ( ! $order_id ) {
            return;
        }

        $this->generate_token_for_order( $order_id );
        $access_data = self::get_access_data( $order_id );
        if ( ! $access_data ) {
            return;
        }

        $expiry_formatted = ! empty( $access_data['expiry'] )
            ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $access_data['expiry'] )
            : '';

        echo '<section class="gw-temporal-access">';
        echo '<h2>Acceso a tu herramienta</h2>';
        echo '<p>Haz clic en el siguiente enlace para acceder (válido por 1 hora):</p>';
        echo '<p><a href="' . esc_url( $access_data['url_with_token'] ) . '" target="_blank">'
            . esc_html( $access_data['url_with_token'] ) . '</a></p>';
        if ( $expiry_formatted ) {
            echo '<p>Válido hasta: <strong>' . esc_html( $expiry_formatted ) . '</strong></p>';
        }
        echo '</section>';
    }

    /**
     * Include the access link in the customer "order completed" email.
     */
    public function show_access_in_email( $order, $sent_to_admin, $plain_text, $email ) {
        if ( empty( $email->id ) || 'customer_completed_order' !== $email->id ) {
            return;
        }

        $order_id = $order->get_id();
        $this->generate_token_for_order( $order_id );
        $access_data = self::get_access_data( $order_id );
        if ( ! $access_data ) {
            return;
        }

        $expiry_formatted = ! empty( $access_data['expiry'] )
            ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $access_data['expiry'] )
            : '';

        if ( $plain_text ) {
            echo "\nAcceso a tu herramienta:\n";
            echo "URL: " . $access_data['url_with_token'] . "\n";
            if ( $expiry_formatted ) {
                echo "Válido hasta: " . $expiry_formatted . "\n";
            }
        } else {
            echo '<h2>Acceso a tu herramienta</h2>';
            echo '<p><a href="' . esc_url( $access_data['url_with_token'] ) . '">'
                . esc_html( $access_data['url_with_token'] ) . '</a></p>';
            if ( $expiry_formatted ) {
                echo '<p>Válido hasta: <strong>' . esc_html( $expiry_formatted ) . '</strong></p>';
            }
        }
    }

    /**
     * Register REST API routes that perform direct reads from the postmeta table.
     */
    public function register_rest_routes() {

        // Listar todos los tokens
        register_rest_route(
            'gw-temporal-access/v1',
            '/db-list-tokens',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'rest_db_list_tokens' ],
                'permission_callback' => '__return_true',
            ]
        );

        // Tokens por email
        register_rest_route(
            'gw-temporal-access/v1',
            '/db-check-email',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'rest_db_check_email' ],
                'args'                => [
                    'email' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                ],
                'permission_callback' => '__return_true',
            ]
        );

        // Validar token concreto
        register_rest_route(
            'gw-temporal-access/v1',
            '/db-validate-token',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'rest_db_validate_token' ],
                'args'                => [
                    'token' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                ],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * List all stored tokens by reading the `wp_postmeta` table and return token details.
     */
    public function rest_db_list_tokens( WP_REST_Request $request ) {
        global $wpdb;

        $table_postmeta = $wpdb->postmeta;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_value 
                 FROM {$table_postmeta}
                 WHERE meta_key = %s",
                self::META_TOKEN
            ),
            ARRAY_A
        );

        $tokens = [];
        $now    = time();

        if ( ! empty( $rows ) ) {
            foreach ( $rows as $row ) {
                $order_id   = (int) $row['post_id'];
                $meta_value = $row['meta_value'];

                if ( empty( $meta_value ) ) {
                    continue;
                }

                $data = json_decode( $meta_value, true );
                if ( empty( $data ) || ! is_array( $data ) ) {
                    continue;
                }

                $data['order_id'] = ! empty( $data['order_id'] ) ? (int) $data['order_id'] : $order_id;
                $data['valido']   = ( ! empty( $data['expira'] ) && $now <= (int) $data['expira'] );

                if ( $data['valido'] ) {
                    $data['tiempo_restante']   = (int) $data['expira'] - $now;
                    $data['minutos_restantes'] = round( $data['tiempo_restante'] / 60 );
                } else {
                    $data['tiempo_restante']   = 0;
                    $data['minutos_restantes'] = 0;
                }

                $tokens[] = $data;
            }
        }

        return new WP_REST_Response(
            [
                'total'  => count( $tokens ),
                'tokens' => $tokens,
            ],
            200
        );
    }

    /**
     * Return all tokens associated with a specific email address. Reads postmeta directly.
     */
    public function rest_db_check_email( WP_REST_Request $request ) {
        global $wpdb;

        $email = sanitize_email( $request->get_param( 'email' ) );

        if ( empty( $email ) || ! is_email( $email ) ) {
            return new WP_REST_Response(
                [
                    'email'        => $email,
                    'tiene_acceso' => false,
                    'motivo'       => 'email_invalido',
                ],
                400
            );
        }

        $table_postmeta = $wpdb->postmeta;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_value 
                 FROM {$table_postmeta}
                 WHERE meta_key = %s",
                self::META_TOKEN
            ),
            ARRAY_A
        );

        $tokens_del_email = [];
        $tokens_activos   = [];
        $now              = time();
        $email_lower      = strtolower( $email );

        if ( ! empty( $rows ) ) {
            foreach ( $rows as $row ) {
                $order_id   = (int) $row['post_id'];
                $meta_value = $row['meta_value'];

                if ( empty( $meta_value ) ) {
                    continue;
                }

                $data = json_decode( $meta_value, true );
                if ( empty( $data ) || ! is_array( $data ) ) {
                    continue;
                }

                if ( empty( $data['email'] ) || strtolower( $data['email'] ) !== $email_lower ) {
                    continue;
                }

                $data['order_id'] = ! empty( $data['order_id'] ) ? (int) $data['order_id'] : $order_id;
                $data['valido']   = ( ! empty( $data['expira'] ) && $now <= (int) $data['expira'] );

                if ( $data['valido'] ) {
                    $data['tiempo_restante']   = (int) $data['expira'] - $now;
                    $data['minutos_restantes'] = round( $data['tiempo_restante'] / 60 );
                } else {
                    $data['tiempo_restante']   = 0;
                    $data['minutos_restantes'] = 0;
                }

                $tokens_del_email[] = $data;
                if ( $data['valido'] ) {
                    $tokens_activos[] = $data;
                }
            }
        }

        $tiene_acceso = ! empty( $tokens_activos );

        return new WP_REST_Response(
            [
                'email'          => $email,
                'tiene_acceso'   => $tiene_acceso,
                'tokens_activos' => $tokens_activos,
                'todos_tokens'   => $tokens_del_email,
            ],
            200
        );
    }

    /**
     * Validate a given token by searching postmeta and checking expiry/state.
     */
    public function rest_db_validate_token( WP_REST_Request $request ) {
        global $wpdb;

        $token = sanitize_text_field( $request->get_param( 'token' ) );

        if ( empty( $token ) ) {
            return new WP_REST_Response(
                [
                    'valido' => false,
                    'motivo' => 'token_faltante',
                ],
                400
            );
        }

        $table_postmeta = $wpdb->postmeta;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT post_id, meta_value 
                 FROM {$table_postmeta}
                 WHERE meta_key = %s
                   AND meta_value LIKE %s
                 LIMIT 1",
                self::META_TOKEN,
                '%' . $wpdb->esc_like( $token ) . '%'
            ),
            ARRAY_A
        );

        if ( ! $row ) {
            return new WP_REST_Response(
                [
                    'valido' => false,
                    'motivo' => 'token_invalido',
                ],
                404
            );
        }

        $order_id   = (int) $row['post_id'];
        $meta_value = $row['meta_value'];
        $data       = json_decode( $meta_value, true );

        if ( empty( $data ) || ! is_array( $data ) || empty( $data['token'] ) ) {
            return new WP_REST_Response(
                [
                    'valido' => false,
                    'motivo' => 'datos_invalidos',
                ],
                500
            );
        }

        if ( $data['token'] !== $token ) {
            return new WP_REST_Response(
                [
                    'valido' => false,
                    'motivo' => 'token_no_coincide',
                ],
                400
            );
        }

        $now = time();
        if ( empty( $data['expira'] ) || $now > (int) $data['expira'] ) {
            return new WP_REST_Response(
                [
                    'valido'   => false,
                    'motivo'   => 'token_expirado',
                    'order_id' => $order_id,
                    'expira'   => isset( $data['expira'] ) ? (int) $data['expira'] : null,
                ],
                200
            );
        }

        return new WP_REST_Response(
            [
                'valido'   => true,
                'order_id' => $order_id,
                'email'    => isset( $data['email'] ) ? $data['email'] : null,
                'expira'   => (int) $data['expira'],
                'estado'   => isset( $data['estado'] ) ? $data['estado'] : null,
            ],
            200
        );
    }
}

new GW_Temporal_Access();