<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class WPTDU_Importer {
	private $overwrite;
	private $dir   = '';
	private $log   = array();
	private $media = array(); // filename => attachment ID (false = failed)
	private $posts = array(); // "type/slug" => array( id, write )

	const IMAGE_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	// WooCommerce pages: page slug key => [ shortcode the theme templates need, option that stores the page ID ].
	const WOO_PAGES = array(
		'shop'     => array( '', 'woocommerce_shop_page_id' ),
		'cart'     => array( '[woocommerce_cart]', 'woocommerce_cart_page_id' ),
		'checkout' => array( '[woocommerce_checkout]', 'woocommerce_checkout_page_id' ),
		'myaccount' => array( '[woocommerce_my_account]', 'woocommerce_myaccount_page_id' ),
		'terms'    => array( '', 'woocommerce_terms_page_id' ),
		'wishlist' => array( '[yith_wcwl_wishlist]', 'yith_wcwl_wishlist_page_id' ),
	);

	const PLACEHOLDER_URL    = 'https://upload.wikimedia.org/wikipedia/commons/1/14/No_Image_Available.jpg';
	const PLACEHOLDER_OPTION = 'wptheme_placeholder_id';
	private $placeholder = null;

	/** ID of the shared default image. Downloaded on first use, reused forever after. */
	private function placeholder_id() {
		if ( $this->placeholder !== null ) return $this->placeholder ?: '';

		$id = (int) get_option( self::PLACEHOLDER_OPTION );
		if ( $id && wp_attachment_is_image( $id ) ) return $this->placeholder = $id;

		$found = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_wptdu_placeholder', 'meta_value' => '1' ) );
		if ( $found && wp_attachment_is_image( $found[0] ) ) {
			update_option( self::PLACEHOLDER_OPTION, $found[0] );
			return $this->placeholder = $found[0];
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Wikimedia rejects requests without a descriptive User-Agent.
		$ua = function ( $args ) {
			$args['user-agent'] = 'WPThemeDataUploader/1.2 (' . home_url( '/' ) . '; ' . get_option( 'admin_email' ) . ')';
			return $args;
		};
		add_filter( 'http_request_args', $ua );
		$tmp = download_url( self::PLACEHOLDER_URL, 60 );
		remove_filter( 'http_request_args', $ua );

		$id = is_wp_error( $tmp ) ? $tmp : media_handle_sideload( array( 'name' => 'no-image-available.jpg', 'tmp_name' => $tmp ), 0 );
		if ( is_wp_error( $id ) ) {
			if ( ! is_wp_error( $tmp ) ) @unlink( $tmp );
			$this->say( 'error', 'Default image could not be downloaded: ' . $id->get_error_message() . '. Image fields are left empty; run the import again with "Overwrite" once this is fixed.' );
			$this->placeholder = false;
			return '';
		}
		update_post_meta( $id, '_wptdu_placeholder', '1' );
		update_option( self::PLACEHOLDER_OPTION, $id );
		$this->say( 'ok', "default image added to Media Library (ID $id)" );
		return $this->placeholder = $id;
	}

	/** Put the default image into every empty image field, including inside repeaters, groups and flexible content. */
	private function with_placeholder( $field, $value ) {
		$type = $field['type'];
		if ( $type === 'image' ) return $value ?: $this->placeholder_id();
		if ( ! is_array( $value ) ) return $value;
		if ( $type === 'group' ) return $this->fill_subfields( $field['sub_fields'], $value );
		if ( $type === 'repeater' || $type === 'flexible_content' ) {
			foreach ( $value as $i => $row ) {
				$subs = $type === 'repeater' ? $field['sub_fields'] : array();
				foreach ( $field['layouts'] ?? array() as $layout ) {
					if ( $layout['name'] === ( $row['acf_fc_layout'] ?? '' ) ) $subs = $layout['sub_fields'];
				}
				$value[ $i ] = $this->fill_subfields( $subs, $row );
			}
		}
		return $value;
	}

	private function fill_subfields( $subs, $row ) {
		foreach ( $subs as $sub ) {
			$name = $sub['name'];
			if ( array_key_exists( $name, $row ) ) $row[ $name ] = $this->with_placeholder( $sub, $row[ $name ] );
			elseif ( $sub['type'] === 'image' ) $row[ $name ] = $this->placeholder_id();
		}
		return $row;
	}

	/** Write the given values, then give every remaining empty image field the default image. */
	private function write_fields( $map, $values, $target, $label ) {
		foreach ( $values as $name => $value ) {
			if ( ! isset( $map[ $name ] ) ) {
				$this->say( 'warn', "$label: no ACF field \"$name\" is assigned to this item" );
				continue;
			}
			update_field( $map[ $name ]['key'], wp_slash( $this->with_placeholder( $map[ $name ], $this->resolve( $value ) ) ), $target );
		}
		foreach ( $map as $name => $field ) {
			if ( $field['type'] !== 'image' || array_key_exists( $name, $values ) || get_field( $field['key'], $target, false ) ) continue;
			$id = $this->placeholder_id();
			if ( $id ) update_field( $field['key'], $id, $target );
		}
	}

	public function __construct( $overwrite = false ) {
		$this->overwrite = (bool) $overwrite;
	}

	private function say( $level, $msg ) { $this->log[] = array( $level, $msg ); }

	public function run_zip( $zip_path ) {
		if ( ! function_exists( 'update_field' ) ) {
			$this->say( 'error', 'ACF Pro is not active. Nothing was imported.' );
			return $this->log;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->say( 'error', 'The PHP zip extension is not enabled on this server.' );
			return $this->log;
		}
		$this->dir = trailingslashit( get_temp_dir() ) . 'wptdu-' . wp_generate_password( 12, false );
		wp_mkdir_p( $this->dir );
		try {
			if ( $this->extract( $zip_path ) ) $this->run();
		} finally {
			$this->rmdir( $this->dir );
		}
		return $this->log;
	}

	/** Extract only .json and image files, never anything executable. */
	private function extract( $zip_path ) {
		$zip = new ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			$this->say( 'error', 'Could not open the zip file.' );
			return false;
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( substr( $name, -1 ) === '/' || strpos( $name, '__MACOSX' ) === 0 ) continue;
			if ( validate_file( $name ) !== 0 || $name[0] === '/' || strpos( $name, '\\' ) !== false ) {
				$this->say( 'warn', "Unsafe path ignored: $name" );
				continue;
			}
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( $ext !== 'json' && ! in_array( $ext, self::IMAGE_EXT, true ) ) {
				$this->say( 'warn', "File type not allowed, ignored: $name" );
				continue;
			}
			$target = $this->dir . '/' . $name;
			wp_mkdir_p( dirname( $target ) );
			file_put_contents( $target, $zip->getFromIndex( $i ) );
		}
		$zip->close();
		// Allow the zip to contain one wrapping folder.
		if ( ! file_exists( $this->dir . '/site.json' ) ) {
			$found = glob( $this->dir . '/*/site.json' );
			if ( count( $found ) !== 1 ) {
				$this->say( 'error', 'site.json was not found in the zip.' );
				return false;
			}
			$this->base = dirname( $found[0] );
		} else {
			$this->base = $this->dir;
		}
		return true;
	}
	private $base = '';

	private function json( $path ) {
		if ( ! file_exists( $path ) ) return null;
		$data = json_decode( file_get_contents( $path ), true );
		if ( ! is_array( $data ) ) {
			$this->say( 'error', basename( $path ) . ': invalid JSON (' . json_last_error_msg() . ')' );
			return false;
		}
		return $data;
	}

	private function run() {
		// Read and validate everything first, so a broken file stops the import before any write.
		$site    = $this->json( $this->base . '/site.json' );
		$options = $this->json( $this->base . '/options.json' );
		$menus   = $this->json( $this->base . '/menus.json' );
		$terms   = $this->json( $this->base . '/terms.json' );
		$items   = array();
		$bad     = $site === false || $options === false || $menus === false || $terms === false;
		foreach ( $terms ? array_keys( $terms ) : array() as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				$this->say( 'error', "terms.json: taxonomy \"$tax\" is not registered. " . ( strpos( $tax, 'product_' ) === 0 ? 'Is WooCommerce active?' : 'Is the right theme active?' ) );
				$bad = true;
			}
		}
		foreach ( glob( $this->base . '/content/*.json' ) as $file ) {
			$data = $this->json( $file );
			if ( $data === false ) { $bad = true; continue; }
			foreach ( isset( $data['slug'] ) ? array( $data ) : $data as $item ) {
				if ( empty( $item['type'] ) || empty( $item['slug'] ) || empty( $item['title'] ) ) {
					$this->say( 'error', basename( $file ) . ': every item needs "type", "slug" and "title".' );
					$bad = true;
				} elseif ( ! post_type_exists( $item['type'] ) ) {
					$this->say( 'error', basename( $file ) . ": post type \"{$item['type']}\" is not registered. " . ( $item['type'] === 'product' ? 'Is WooCommerce active?' : 'Is the right theme active?' ) );
					$bad = true;
				} else {
					$items[] = $item;
				}
			}
		}
		if ( $bad ) { $this->say( 'error', 'Fix the errors above. Nothing was imported.' ); return; }

		// Terms first, so posts can be assigned to them.
		if ( $terms ) $this->fill_terms( $terms );

		// Pass 1: create all posts, so they can reference each other.
		foreach ( $items as $item ) $this->upsert_post( $item );

		// Front page must be set before fields, because ACF location rules can depend on it.
		$this->apply_site( $site );

		// Pass 2: content, images, ACF fields.
		foreach ( $items as $item ) $this->fill_post( $item );

		if ( $options ) $this->fill_options( $options );
		if ( $menus ) $this->fill_menus( $menus );
		flush_rewrite_rules();
		$this->say( 'ok', 'Import finished.' );
	}

	private function fill_terms( $all ) {
		foreach ( $all as $tax => $terms ) {
			foreach ( $terms as $t ) {
				if ( empty( $t['slug'] ) || empty( $t['name'] ) ) {
					$this->say( 'warn', "terms.json: a term in $tax has no slug or name, skipped" );
					continue;
				}
				$key      = "$tax/{$t['slug']}";
				$existing = get_term_by( 'slug', $t['slug'], $tax );
				if ( $existing && ! $this->overwrite ) { $this->say( 'skip', "term $key already exists" ); continue; }
				$parent = ! empty( $t['parent'] ) ? get_term_by( 'slug', $t['parent'], $tax ) : false;
				$args   = array(
					'slug' => $t['slug'], 'name' => wp_slash( $t['name'] ),
					'description' => wp_slash( $t['description'] ?? '' ), 'parent' => $parent ? $parent->term_id : 0,
				);
				$res = $existing ? wp_update_term( $existing->term_id, $tax, $args ) : wp_insert_term( $args['name'], $tax, $args );
				if ( is_wp_error( $res ) ) { $this->say( 'error', "term $key: " . $res->get_error_message() ); continue; }
				if ( $tax === 'product_cat' && array_key_exists( 'thumbnail', $t ) ) {
					$thumb = $this->resolve( $t['thumbnail'] ) ?: $this->placeholder_id();
					if ( $thumb ) update_term_meta( $res['term_id'], 'thumbnail_id', $thumb );
				}
				$this->write_fields( $this->field_map( array( 'taxonomy' => $tax ) ), $t['fields'] ?? array(), 'term_' . $res['term_id'], "term $key" );
				$this->say( 'ok', "term $key" );
			}
		}
	}

	private function upsert_post( $item ) {
		$key   = $item['type'] . '/' . $item['slug'];
		$found = get_posts( array(
			'post_type' => $item['type'], 'name' => $item['slug'], 'numberposts' => 1,
			'post_status' => array( 'publish', 'draft', 'private', 'pending', 'future' ),
		) );
		if ( $found ) {
			$this->posts[ $key ] = array( $found[0]->ID, $this->overwrite );
			$this->woo_page( $item, $found[0]->ID );
			if ( ! $this->overwrite ) $this->say( 'skip', "$key already exists" );
			return;
		}
		$id = wp_insert_post( array(
			'post_type' => $item['type'], 'post_name' => $item['slug'],
			'post_title' => wp_slash( $item['title'] ), 'post_status' => $item['status'] ?? 'publish',
		), true );
		if ( is_wp_error( $id ) ) {
			$this->say( 'error', "$key: " . $id->get_error_message() );
			return;
		}
		$this->posts[ $key ] = array( $id, true );
		$this->woo_page( $item, $id );
	}

	/** "woo_page": "shop|cart|checkout|myaccount|terms|wishlist" marks a page as a WooCommerce page and makes sure it uses the shortcode. */
	private function woo_page( $item, $id ) {
		$kind = $item['woo_page'] ?? '';
		if ( ! $kind ) return;
		if ( ! isset( self::WOO_PAGES[ $kind ] ) ) {
			$this->say( 'warn', "woo_page \"$kind\" is unknown (use shop, cart, checkout, myaccount, terms or wishlist)" );
			return;
		}
		list( $shortcode, $option ) = self::WOO_PAGES[ $kind ];
		if ( $kind === 'wishlist' ? ! defined( 'YITH_WCWL' ) : ! class_exists( 'WooCommerce' ) ) {
			$this->say( 'warn', "page/{$item['slug']}: " . ( $kind === 'wishlist' ? 'YITH Wishlist' : 'WooCommerce' ) . ' is not active, page type not assigned' );
			return;
		}
		update_option( $option, $id );
		if ( $shortcode && strpos( (string) get_post_field( 'post_content', $id ), rtrim( $shortcode, ']' ) ) === false ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => $shortcode ) );
			$this->say( 'ok', "page/{$item['slug']}: now uses $shortcode (the theme's WooCommerce templates only apply to the shortcode, not the block)" );
		}
	}

	private function fill_post( $item ) {
		$key = $item['type'] . '/' . $item['slug'];
		if ( empty( $this->posts[ $key ] ) || ! $this->posts[ $key ][1] ) return;
		$id = $this->posts[ $key ][0];

		wp_update_post( wp_slash( array(
			'ID'           => $id,
			'post_title'   => $item['title'],
			'post_status'  => $item['status'] ?? 'publish',
			'post_content' => (string) $this->resolve( $item['content'] ?? '' ) ?: ( self::WOO_PAGES[ $item['woo_page'] ?? '' ][0] ?? '' ),
			'post_excerpt' => $item['excerpt'] ?? $item['short_description'] ?? '',
			'menu_order'   => (int) ( $item['menu_order'] ?? 0 ),
		) ) );
		if ( $item['type'] === 'page' ) {
			update_post_meta( $id, '_wp_page_template', $item['template'] ?? 'default' );
		}
		if ( array_key_exists( 'featured_image', $item ) || $item['type'] === 'product' ) {
			$img = $this->resolve( $item['featured_image'] ?? '' ) ?: $this->placeholder_id();
			if ( $img ) set_post_thumbnail( $id, $img );
		}
		foreach ( $item['terms'] ?? array() as $tax => $slugs ) {
			$ids = array();
			foreach ( (array) $slugs as $slug ) {
				$term = taxonomy_exists( $tax ) ? get_term_by( 'slug', $slug, $tax ) : false;
				if ( $term ) $ids[] = $term->term_id;
				else $this->say( 'warn', "$key: term \"$tax/$slug\" not found" );
			}
			if ( $ids ) wp_set_object_terms( $id, $ids, $tax );
		}
		$this->write_fields( $this->field_map( array( 'post_id' => $id ) ), $item['fields'] ?? array(), $id, $key );
		if ( $item['type'] === 'product' ) $this->fill_product( $item, $id, $key );
		$this->say( 'ok', $key );
	}

	/** Price, SKU, stock, gallery, attributes and variations, saved through WooCommerce's own product classes. */
	private function fill_product( $item, $id, $key ) {
		if ( ! class_exists( 'WC_Product_Simple' ) ) return;
		$type = ( $item['product_type'] ?? 'simple' ) === 'variable' ? 'variable' : 'simple';
		wp_set_object_terms( $id, $type, 'product_type' );
		$product = $type === 'variable' ? new WC_Product_Variable( $id ) : new WC_Product_Simple( $id );

		try {
			if ( $type === 'simple' ) {
				$product->set_regular_price( (string) ( $item['price'] ?? '' ) );
				$product->set_sale_price( (string) ( $item['sale_price'] ?? '' ) );
			}
			if ( ! empty( $item['sku'] ) ) $product->set_sku( (string) $item['sku'] );
			$product->set_featured( ! empty( $item['featured'] ) );
			$product->set_virtual( ! empty( $item['virtual'] ) );
			if ( isset( $item['weight'] ) ) $product->set_weight( (string) $item['weight'] );
			if ( array_key_exists( 'stock_quantity', $item ) && $item['stock_quantity'] !== null ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( (int) $item['stock_quantity'] );
			}
			$product->set_stock_status( $item['stock_status'] ?? 'instock' );
			$product->set_catalog_visibility( 'visible' );

			$gallery = array();
			foreach ( (array) ( $item['gallery'] ?? array() ) as $img ) {
				$gid = $this->resolve( $img ) ?: $this->placeholder_id();
				if ( $gid ) $gallery[] = (int) $gid;
			}
			$product->set_gallery_image_ids( $gallery );

			$attributes = array();
			foreach ( (array) ( $item['attributes'] ?? array() ) as $pos => $a ) {
				$attr = new WC_Product_Attribute();
				$attr->set_id( 0 );
				$attr->set_name( $a['name'] );
				$attr->set_options( array_map( 'strval', (array) $a['options'] ) );
				$attr->set_position( $pos );
				$attr->set_visible( $a['visible'] ?? true );
				$attr->set_variation( $type === 'variable' && ( $a['variation'] ?? true ) );
				$attributes[] = $attr;
			}
			$product->set_attributes( $attributes );
			$product->save();
		} catch ( Exception $e ) {
			$this->say( 'error', "$key: " . $e->getMessage() );
			return;
		}

		if ( $type !== 'variable' ) return;
		foreach ( $product->get_children() as $child_id ) wp_delete_post( $child_id, true );
		foreach ( (array) ( $item['variations'] ?? array() ) as $v ) {
			try {
				$variation = new WC_Product_Variation();
				$variation->set_parent_id( $id );
				$attrs = array();
				foreach ( (array) $v['attributes'] as $name => $value ) $attrs[ sanitize_title( $name ) ] = (string) $value;
				$variation->set_attributes( $attrs );
				$variation->set_regular_price( (string) ( $v['price'] ?? '' ) );
				$variation->set_sale_price( (string) ( $v['sale_price'] ?? '' ) );
				if ( ! empty( $v['sku'] ) ) $variation->set_sku( (string) $v['sku'] );
				$variation->set_stock_status( $v['stock_status'] ?? 'instock' );
				$vimg = $this->resolve( $v['image'] ?? '' ) ?: $this->placeholder_id();
				if ( $vimg ) $variation->set_image_id( (int) $vimg );
				$variation->save();
			} catch ( Exception $e ) {
				$this->say( 'error', "$key variation: " . $e->getMessage() );
			}
		}
		WC_Product_Variable::sync( $id );
		wc_delete_product_transients( $id );
	}

	/** Top-level field name => field definition, for the field groups matching a location. */
	private function field_map( $where ) {
		$map = array();
		foreach ( acf_get_field_groups( $where ) as $group ) {
			foreach ( acf_get_fields( $group ) as $field ) {
				if ( $field['name'] !== '' ) $map[ $field['name'] ] = $field;
			}
		}
		return $map;
	}

	private function fill_options( $options ) {
		$map = array();
		foreach ( (array) acf_get_options_pages() as $page ) {
			$map += $this->field_map( array( 'options_page' => $page['menu_slug'] ) );
		}
		$written = 0;
		foreach ( $options as $name => $value ) {
			if ( ! isset( $map[ $name ] ) ) {
				$this->say( 'warn', "options: no ACF field \"$name\" on any options page" );
				continue;
			}
			$current = get_field( $name, 'option', false );
			if ( ! $this->overwrite && $current !== null && $current !== false && $current !== '' && $current !== array() ) continue;
			update_field( $map[ $name ]['key'], wp_slash( $this->with_placeholder( $map[ $name ], $this->resolve( $value ) ) ), 'option' );
			$written++;
		}
		$this->write_fields( $map, array_intersect_key( array(), $map ), 'option', 'options' );
		$this->say( 'ok', "options: $written field(s) written" );
	}

	private function apply_site( $site ) {
		foreach ( array( 'front_page' => 'page_on_front', 'posts_page' => 'page_for_posts' ) as $k => $opt ) {
			if ( empty( $site[ $k ] ) || ( get_option( $opt ) && ! $this->overwrite ) ) continue;
			$id = $this->find_id( 'page/' . $site[ $k ] );
			if ( ! $id ) { $this->say( 'warn', "site.json: page \"{$site[$k]}\" not found for $k" ); continue; }
			update_option( $opt, $id );
			update_option( 'show_on_front', 'page' );
		}
		if ( ! empty( $site['woocommerce'] ) && class_exists( 'WooCommerce' ) ) {
			if ( $this->overwrite || ! get_option( 'wptdu_woo_options_done' ) ) {
				foreach ( (array) $site['woocommerce'] as $opt => $value ) {
					if ( strpos( $opt, 'woocommerce_' ) === 0 ) update_option( $opt, is_array( $value ) ? $value : (string) $value );
				}
				update_option( 'wptdu_woo_options_done', 1 );
				$this->say( 'ok', 'WooCommerce settings applied' );
			} else {
				$this->say( 'skip', 'WooCommerce settings were applied on an earlier import' );
			}
		}
		foreach ( array( 'blogname', 'blogdescription' ) as $opt ) {
			if ( $this->overwrite && isset( $site[ $opt ] ) ) update_option( $opt, sanitize_text_field( $site[ $opt ] ) );
		}
	}

	private function fill_menus( $menus ) {
		$locations = get_theme_mod( 'nav_menu_locations', array() );
		foreach ( $menus as $location => $menu ) {
			$existing = wp_get_nav_menu_object( $menu['name'] );
			if ( $existing && ! $this->overwrite ) {
				$this->say( 'skip', "menu \"{$menu['name']}\" already exists" );
				continue;
			}
			if ( $existing ) wp_delete_nav_menu( $existing->term_id );
			$menu_id = wp_create_nav_menu( $menu['name'] );
			if ( is_wp_error( $menu_id ) ) { $this->say( 'error', $menu_id->get_error_message() ); continue; }
			$this->add_menu_items( $menu_id, $menu['items'] ?? array(), 0 );
			$locations[ $location ] = $menu_id;
			$this->say( 'ok', "menu \"{$menu['name']}\" => $location" );
		}
		set_theme_mod( 'nav_menu_locations', $locations );
	}

	private function add_menu_items( $menu_id, $items, $parent ) {
		foreach ( $items as $i => $it ) {
			$args = array(
				'menu-item-title' => $it['title'], 'menu-item-status' => 'publish',
				'menu-item-parent-id' => $parent, 'menu-item-position' => 0,
			);
			$id = ! empty( $it['object'] ) ? $this->find_id( $it['object'] ) : 0;
			if ( $id ) {
				$args += array( 'menu-item-type' => 'post_type', 'menu-item-object' => get_post_type( $id ), 'menu-item-object-id' => $id );
			} else {
				$args += array( 'menu-item-type' => 'custom', 'menu-item-url' => $this->resolve( $it['url'] ?? '#' ) );
			}
			$item_id = wp_update_nav_menu_item( $menu_id, 0, $args );
			if ( ! is_wp_error( $item_id ) && ! empty( $it['children'] ) ) $this->add_menu_items( $menu_id, $it['children'], $item_id );
		}
	}

	private function find_id( $ref ) {
		if ( isset( $this->posts[ $ref ] ) ) return $this->posts[ $ref ][0];
		list( $type, $slug ) = array_pad( explode( '/', $ref, 2 ), 2, '' );
		$found = get_posts( array( 'post_type' => $type, 'name' => $slug, 'numberposts' => 1, 'post_status' => 'any' ) );
		return $found ? $found[0]->ID : 0;
	}

	/** Replace @media:, @id:, @term:, @url: tokens, recursively. */
	private function resolve( $value ) {
		if ( is_array( $value ) ) return array_map( array( $this, 'resolve' ), $value );
		if ( ! is_string( $value ) ) return $value;
		if ( strpos( $value, '@media:' ) === 0 ) return $this->import_media( substr( $value, 7 ) );
		if ( strpos( $value, '@id:' ) === 0 ) return $this->find_id( substr( $value, 4 ) );
		if ( strpos( $value, '@term:' ) === 0 ) {
			list( $tax, $slug ) = array_pad( explode( '/', substr( $value, 6 ), 2 ), 2, '' );
			$term = taxonomy_exists( $tax ) ? get_term_by( 'slug', $slug, $tax ) : false;
			if ( ! $term ) $this->say( 'warn', "term \"$tax/$slug\" not found" );
			return $term ? $term->term_id : '';
		}
		if ( strpos( $value, '@url:' ) === 0 ) {
			$ref = substr( $value, 5 );
			if ( $ref === 'home' ) return home_url( '/' );
			$id = $this->find_id( $ref );
			if ( ! $id ) { $this->say( 'warn', "link target \"$ref\" not found" ); return '#'; }
			return get_permalink( $id );
		}
		return $value;
	}

	private function import_media( $name ) {
		if ( $name === 'placeholder' ) return $this->placeholder_id();
		if ( array_key_exists( $name, $this->media ) ) return $this->media[ $name ] ?: $this->placeholder_id();
		$path = $this->base . '/media/' . $name;
		if ( validate_file( $name ) !== 0 || ! is_file( $path ) ) {
			$this->media[ $name ] = false;
			return $this->placeholder_id();
		}
		$hash  = md5_file( $path );
		$found = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_wptdu_hash', 'meta_value' => $hash ) );
		if ( $found ) return $this->media[ $name ] = $found[0];

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( basename( $name ) );
		copy( $path, $tmp );
		$id = media_handle_sideload( array( 'name' => basename( $name ), 'tmp_name' => $tmp ), 0 );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp );
			$this->say( 'warn', "media/$name: " . $id->get_error_message() );
			$this->media[ $name ] = false;
			return '';
		}
		update_post_meta( $id, '_wptdu_hash', $hash );
		return $this->media[ $name ] = $id;
	}

	private function rmdir( $dir ) {
		if ( ! is_dir( $dir ) ) return;
		foreach ( scandir( $dir ) as $f ) {
			if ( $f === '.' || $f === '..' ) continue;
			is_dir( "$dir/$f" ) ? $this->rmdir( "$dir/$f" ) : unlink( "$dir/$f" );
		}
		rmdir( $dir );
	}
}
