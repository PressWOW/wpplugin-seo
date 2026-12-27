<?php
/**
 * Frontend admin bar SEO dashboard.
 *
 * @package PressWOW\SEO\Features\SeoMeta
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SeoMeta;

/**
 * Renders the frontend admin-bar SEO indicator, panel, and inline styles.
 */
final class Admin_Bar_Dashboard {

	/**
	 * Constructor.
	 *
	 * @param \Closure(int): bool $resolve_noindex  Resolves effective noindex for a post ID.
	 * @param \Closure(int): bool $resolve_nofollow Resolves effective nofollow for a post ID.
	 */
	public function __construct(
		private readonly \Closure $resolve_noindex,
		private readonly \Closure $resolve_nofollow,
	) {}

	/**
	 * Register frontend admin-bar hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_menu' ), 100 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_inline_css' ), 99 );
	}

	/**
	 * Add SEO dashboard panel to the admin bar on frontend singular pages.
	 *
	 * @param mixed $admin_bar Admin bar instance.
	 * @return void
	 */
	public function add_admin_bar_menu( mixed $admin_bar ): void {
		if ( ! $admin_bar instanceof \WP_Admin_Bar ) {
			return;
		}

		if ( ! is_singular() || ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}

		$title       = (string) get_post_meta( $post_id, '_pwseo_title', true );
		$description = (string) get_post_meta( $post_id, '_pwseo_description', true );
		$noindex     = ( $this->resolve_noindex )( $post_id );
		$nofollow    = ( $this->resolve_nofollow )( $post_id );
		$og_type     = is_front_page() ? 'website' : 'article';
		$has_warning = $noindex || $nofollow;

		// Top-level indicator dot.
		$dot_class = $has_warning ? 'pwseo-dot--warn' : 'pwseo-dot--ok';
		$icon      = wp_get_icon( 'core-admin/search', array( 'size' => 16 ) );

		$admin_bar->add_node(
			array(
				'id'    => 'pwseo',
				'title' => '<span class="ab-icon svg-icon" aria-hidden="true">' . $icon . '</span>'
					. 'SEO <span class="pwseo-dot ' . esc_attr( $dot_class ) . '"></span>',
			)
		);

		// Single sub-node containing the entire dashboard panel.
		$admin_bar->add_node(
			array(
				'parent' => 'pwseo',
				'id'     => 'pwseo-panel',
				'title'  => $this->render_dashboard(
					$post_id,
					$title,
					$description,
					$noindex,
					$nofollow,
					$og_type
				),
			)
		);
	}

	/**
	 * Calculate SEO completeness score (0–100).
	 *
	 * @param string $title       Custom SEO title.
	 * @param string $description Meta description.
	 * @param bool   $noindex     Resolved noindex.
	 * @return int Score 0–100.
	 */
	public function calculate_seo_score( string $title, string $description, bool $noindex ): int {
		$score      = 0;
		$char_count = mb_strlen( $description );

		// Custom title: 30 points.
		if ( '' !== $title ) {
			$score += 30;
		}

		// Has description: 30 points.
		if ( $char_count > 0 ) {
			$score += 30;
		}

		// Description in optimal range (120–160): 20 points, partial if present but wrong length.
		if ( $char_count >= 120 && $char_count <= 160 ) {
			$score += 20;
		} elseif ( $char_count > 0 ) {
			$score += 10;
		}

		// Indexable: 20 points.
		if ( ! $noindex ) {
			$score += 20;
		}

		return $score;
	}

	/**
	 * Build the dashboard panel HTML for the admin bar dropdown.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $title       SEO title override.
	 * @param string $description SEO description.
	 * @param bool   $noindex     Resolved noindex.
	 * @param bool   $nofollow    Resolved nofollow.
	 * @param string $og_type     Open Graph type.
	 * @return string Dashboard HTML.
	 */
	public function render_dashboard(
		int $post_id,
		string $title,
		string $description,
		bool $noindex,
		bool $nofollow,
		string $og_type,
	): string {
		ob_start();

		$char_count  = mb_strlen( $description );
		$bar_percent = min( 100, (int) round( ( $char_count / 160 ) * 100 ) );
		$bar_mod     = match ( true ) {
			0 === $char_count                        => 'empty',
			$char_count >= 120 && $char_count <= 160 => 'good',
			$char_count > 160                        => 'over',
			default                                  => 'short',
		};

		$score     = $this->calculate_seo_score( $title, $description, $noindex );
		$score_mod = match ( true ) {
			$score >= 80 => 'good',
			$score >= 50 => 'ok',
			default      => 'low',
		};

		$display_title = '' !== $title ? $title : get_the_title( $post_id );
		$edit_link     = get_edit_post_link( $post_id );

		?>
		<div class="pwseo-d">
			<!-- SEO Score -->
			<div class="pwseo-d__score">
				<div class="pwseo-d__score-header">
					<span class="pwseo-d__score-label"><?php esc_html_e( 'SEO Score', 'presswow-seo' ); ?></span>
					<span class="pwseo-d__score-value pwseo-d__score-value--<?php echo esc_attr( $score_mod ); ?>"><?php echo esc_html( (string) $score ); ?>%</span>
				</div>
				<div class="pwseo-d__score-track">
					<div class="pwseo-d__score-fill pwseo-d__score-fill--<?php echo esc_attr( $score_mod ); ?>" style="width:<?php echo esc_attr( (string) $score ); ?>%"></div>
				</div>
			</div>

			<!-- Title -->
			<div class="pwseo-d__row">
				<span class="pwseo-d__label"><?php esc_html_e( 'Title', 'presswow-seo' ); ?></span>
		<?php if ( '' !== $title ) : ?>
					<span class="pwseo-d__badge pwseo-d__badge--success"><?php esc_html_e( 'Custom', 'presswow-seo' ); ?></span>
				<?php else : ?>
					<span class="pwseo-d__badge"><?php esc_html_e( 'Post title', 'presswow-seo' ); ?></span>
				<?php endif; ?>
			</div>
			<div class="pwseo-d__text<?php echo '' === $title ? ' pwseo-d__text--muted' : ''; ?>"><?php echo esc_html( $display_title ); ?></div>

			<div class="pwseo-d__sep"></div>

			<!-- Description -->
			<div class="pwseo-d__row">
				<span class="pwseo-d__label"><?php esc_html_e( 'Description', 'presswow-seo' ); ?></span>
		<?php if ( $char_count > 0 ) : ?>
					<span class="pwseo-d__chars pwseo-d__chars--<?php echo esc_attr( $bar_mod ); ?>"><?php echo esc_html( (string) $char_count ); ?>/160</span>
				<?php endif; ?>
			</div>
		<?php if ( $char_count > 0 ) : ?>
				<div class="pwseo-d__track"><div class="pwseo-d__fill pwseo-d__fill--<?php echo esc_attr( $bar_mod ); ?>" style="width:<?php echo esc_attr( (string) $bar_percent ); ?>%"></div></div>
				<div class="pwseo-d__text pwseo-d__text--small"><?php echo esc_html( $char_count > 90 ? mb_substr( $description, 0, 90 ) . "\u{2026}" : $description ); ?></div>
			<?php else : ?>
				<div class="pwseo-d__text pwseo-d__text--muted"><?php esc_html_e( 'Not set', 'presswow-seo' ); ?></div>
			<?php endif; ?>

			<div class="pwseo-d__sep"></div>

			<!-- Robots + OG in one line -->
			<div class="pwseo-d__row">
				<span class="pwseo-d__label"><?php esc_html_e( 'Robots', 'presswow-seo' ); ?></span>
				<span class="pwseo-d__inline-badges">
					<span class="pwseo-d__badge<?php echo $noindex ? ' pwseo-d__badge--warning' : ' pwseo-d__badge--success'; ?>"><?php echo esc_html( $noindex ? 'noindex' : 'index' ); ?></span>
					<span class="pwseo-d__badge<?php echo $nofollow ? ' pwseo-d__badge--warning' : ' pwseo-d__badge--success'; ?>"><?php echo esc_html( $nofollow ? 'nofollow' : 'follow' ); ?></span>
				</span>
			</div>

			<div class="pwseo-d__row">
				<span class="pwseo-d__label"><?php esc_html_e( 'OG Type', 'presswow-seo' ); ?></span>
				<span class="pwseo-d__badge"><?php echo esc_html( $og_type ); ?></span>
			</div>

		<?php if ( is_string( $edit_link ) && '' !== $edit_link ) : ?>
				<a class="pwseo-d__edit" href="<?php echo esc_url( $edit_link ); ?>">
			<?php esc_html_e( 'Edit SEO Settings', 'presswow-seo' ); ?>
					<span class="pwseo-d__edit-icon" aria-hidden="true"><?php echo wp_get_icon( 'core-admin/pencil', array( 'size' => 14 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core SVG icon markup. ?></span>
				</a>
		<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Output inline CSS for admin bar SEO dashboard.
	 *
	 * @return void
	 */
	public function enqueue_inline_css(): void {
		if ( ! is_singular() || ! is_admin_bar_showing() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$css = <<<'CSS'
			/* ── Top-level button ── */
			#wpadminbar #wp-admin-bar-pwseo > .ab-item .ab-icon.svg-icon {
				display: inline-flex;
				align-items: center;
				height: 32px;
				margin-right: 6px;
				padding: 0;
			}
			#wpadminbar #wp-admin-bar-pwseo > .ab-item .ab-icon.svg-icon svg {
				width: 16px;
				height: 16px;
				fill: currentColor;
			}
			#wpadminbar .pwseo-dot {
				display: inline-block;
				width: 7px;
				height: 7px;
				border-radius: 50%;
				margin-left: 4px;
				vertical-align: middle;
				position: relative;
				top: -1px;
			}
			#wpadminbar .pwseo-dot--ok  { background: #00a32a; }
			#wpadminbar .pwseo-dot--warn { background: #dba617; }

			/* ── Dropdown wrapper ── */
			#wpadminbar #wp-admin-bar-pwseo > .ab-sub-wrapper {
				width: 340px !important;
			}
			#wpadminbar #wp-admin-bar-pwseo ul.ab-submenu {
				padding: 0 !important;
			}

			/* ── Reset default sub-item styles on panel ── */
			#wpadminbar #wp-admin-bar-pwseo-panel,
			#wpadminbar #wp-admin-bar-pwseo-panel > .ab-item,
			#wpadminbar #wp-admin-bar-pwseo-panel > .ab-item:hover,
			#wpadminbar #wp-admin-bar-pwseo-panel > .ab-item:focus {
				all: unset !important;
				display: block !important;
				cursor: default !important;
				box-sizing: border-box !important;
			}

			/* ── Dashboard root ── */
			#wpadminbar .pwseo-d {
				padding: 12px;
				font: 13px/1.4 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
				color: rgb(255 255 255 / 92%);
			}

			/* ── SEO Score bar ── */
			#wpadminbar .pwseo-d__score {
				background: rgb(255 255 255 / 7%);
				border: 1px solid rgb(255 255 255 / 14%);
				border-radius: 6px;
				padding: 10px 12px;
				margin-bottom: 12px;
			}
			#wpadminbar .pwseo-d__score-header {
				display: flex;
				align-items: baseline;
				justify-content: space-between;
				margin-bottom: 8px;
			}
			#wpadminbar .pwseo-d__score-label {
				font-size: 11px;
				font-weight: 600;
				text-transform: uppercase;
				letter-spacing: .3px;
				color: rgb(255 255 255 / 72%);
			}
			#wpadminbar .pwseo-d__score-value {
				font-size: 13px;
				font-weight: 600;
				font-variant-numeric: tabular-nums;
			}
			#wpadminbar .pwseo-d__score-value--good { color: #46b450; }
			#wpadminbar .pwseo-d__score-value--ok   { color: #f0b849; }
			#wpadminbar .pwseo-d__score-value--low  { color: #f86368; }
			#wpadminbar .pwseo-d__score-track {
				height: 4px;
				background: rgb(255 255 255 / 16%);
				border-radius: 2px;
				overflow: hidden;
			}
			#wpadminbar .pwseo-d__score-fill {
				height: 100%;
				border-radius: 2px;
				transition: width .3s ease;
			}
			#wpadminbar .pwseo-d__score-fill--good { background: #46b450; }
			#wpadminbar .pwseo-d__score-fill--ok   { background: #f0b849; }
			#wpadminbar .pwseo-d__score-fill--low  { background: #f86368; }

			/* ── Row (label + badge on one line) ── */
			#wpadminbar .pwseo-d__row {
				display: flex;
				align-items: center;
				justify-content: space-between;
				margin-bottom: 4px;
			}
			#wpadminbar .pwseo-d__label {
				font-size: 11px;
				font-weight: 600;
				color: rgb(255 255 255 / 72%);
			}

			/* ── Separator ── */
			#wpadminbar .pwseo-d__sep {
				height: 1px;
				background: rgb(255 255 255 / 12%);
				margin: 10px 0;
			}

			/* ── Text values ── */
			#wpadminbar .pwseo-d__text {
				font-size: 13px;
				line-height: 1.4;
				color: #fff;
				overflow: hidden;
				text-overflow: ellipsis;
				display: -webkit-box;
				-webkit-line-clamp: 2;
				-webkit-box-orient: vertical;
				word-break: break-word;
			}
			#wpadminbar .pwseo-d__text--muted {
				color: rgb(255 255 255 / 68%);
				font-style: italic;
			}
			#wpadminbar .pwseo-d__text--small {
				font-size: 12px;
				color: rgb(255 255 255 / 80%);
				margin-top: 4px;
			}

			/* ── Small badge / tag ── */
			#wpadminbar .pwseo-d__badge {
				font-size: 11px;
				font-weight: 500;
				padding: 1px 8px;
				line-height: 18px;
				border-radius: 4px;
				background: rgb(255 255 255 / 12%);
				color: rgb(255 255 255 / 86%);
				white-space: nowrap;
			}
			#wpadminbar .pwseo-d__badge--success {
				background: rgb(70 180 80 / 20%);
				color: #68de7c;
			}
			#wpadminbar .pwseo-d__badge--warning {
				background: rgb(240 184 73 / 20%);
				color: #f0c33c;
			}
			#wpadminbar .pwseo-d__inline-badges {
				display: flex;
				gap: 4px;
			}

			/* ── Char count ── */
			#wpadminbar .pwseo-d__chars {
				font-size: 11px;
				font-weight: 600;
				font-variant-numeric: tabular-nums;
				color: rgb(255 255 255 / 72%);
			}
			#wpadminbar .pwseo-d__chars--good  { color: #68de7c; }
			#wpadminbar .pwseo-d__chars--short { color: #f0c33c; }
			#wpadminbar .pwseo-d__chars--over  { color: #f86368; }

			/* ── Description progress bar ── */
			#wpadminbar .pwseo-d__track {
				height: 3px;
				background: rgb(255 255 255 / 16%);
				border-radius: 2px;
				overflow: hidden;
				margin-top: 2px;
			}
			#wpadminbar .pwseo-d__fill {
				height: 100%;
				border-radius: 2px;
			}
			#wpadminbar .pwseo-d__fill--good  { background: #46b450; }
			#wpadminbar .pwseo-d__fill--short { background: #f0b849; }
			#wpadminbar .pwseo-d__fill--over  { background: #f86368; }

			/* ── Edit link (WP button style) ── */
			#wpadminbar .pwseo-d__edit,
			#wpadminbar .pwseo-d__edit:link,
			#wpadminbar .pwseo-d__edit:visited {
				display: flex !important;
				align-items: center;
				justify-content: center;
				gap: 6px;
				margin-top: 12px;
				padding: 6px 12px;
				border: 1px solid rgb(255 255 255 / 32%) !important;
				border-radius: 4px;
				background: rgb(255 255 255 / 8%) !important;
				font-size: 12px;
				font-weight: 500;
				color: #fff !important;
				text-decoration: none !important;
				cursor: pointer !important;
			}
			#wpadminbar .pwseo-d__edit:hover,
			#wpadminbar .pwseo-d__edit:focus {
				background: var(--wp-admin-theme-color, #3858e9) !important;
				border-color: var(--wp-admin-theme-color, #3858e9) !important;
				color: #fff !important;
			}
			#wpadminbar .pwseo-d__edit-icon {
				display: inline-flex;
				align-items: center;
				justify-content: center;
				line-height: 1;
			}
			#wpadminbar .pwseo-d__edit-icon svg {
				width: 14px;
				height: 14px;
				fill: currentColor;
			}
CSS;

		wp_add_inline_style( 'admin-bar', $css );
	}
}
