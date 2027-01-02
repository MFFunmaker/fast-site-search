<?php
/**
 * The settings page, as SettingsPage shows it.
 *
 * @package IkesFastSiteSearch
 * @var array<string, mixed>  $settings From SiteSettings::all().
 * @var array<string, string> $tabs     The name and the label of each tab.
 * @var string                $tab      The one that is shown.
 */

namespace IkesFastSiteSearch\Administration\WordPress;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- SettingsPage::show() includes this file, so nothing here is global.

/**
 * Which tab a section is on. Those of the other tabs are on the page too, so what isn't saved yet stays when somebody goes there.
 */
$on = static function ( string $name ) use ( $tab ): void {
	printf( 'data-on="%s"%s', esc_attr( $name ), $name === $tab ? '' : ' hidden' );
};

/**
 * One field with its slider. An empty one is the template for custom fields that are added on the page.
 */
$show_field = static function ( array $field ) use ( $settings ): void {
	// An ID has no spaces, and the names of two custom fields may differ in nothing else. Of "a&amp;b" a browser would make "a&b",
	// because esc_attr() and esc_html() leave it as it is.
	$name  = rawurlencode( $field['name'] );
	$id    = "fss-field-$name";
	$label = htmlspecialchars( $field['label'] );
	$value = $field['weight'] > 0 ? (string) $field['weight'] : __( 'Off', 'ikes-fast-site-search' );
	$style = sprintf( '--at:%s;--usual:%s', $field['weight'] / $settings['most'], $field['usual'] / $settings['most'] );
	?>
	<div class="fss-field" data-field="<?php echo esc_attr( $name ); ?>" data-usual="<?php echo esc_attr( (string) $field['usual'] ); ?>"<?php echo $field['is_custom'] ? ' data-custom' : ''; ?>>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<span class="fss-slider" style="<?php echo esc_attr( $style ); ?>">
			<span class="fss-track"><span class="fss-fill"></span></span>
			<span class="fss-marks"></span>
			<input type="range" id="<?php echo esc_attr( $id ); ?>" min="0" max="<?php echo esc_attr( (string) $settings['most'] ); ?>" step="1" value="<?php echo esc_attr( (string) $field['weight'] ); ?>">
			<span class="fss-thumb"></span>
		</span>
		<span class="fss-value" aria-hidden="true" data-off="<?php esc_attr_e( 'Off', 'ikes-fast-site-search' ); ?>"><?php echo esc_html( $value ); ?></span>
		<?php if ( $field['is_custom'] ) : ?>
			<button type="button" class="fss-remove" data-remove-field></button>
		<?php endif; ?>
	</div>
	<?php
};

/**
 * One of the words that count as one another.
 */
$show_word = static function ( string $word ): void {
	?>
	<span class="fss-word" data-word="<?php echo esc_attr( $word ); ?>"><button type="button" tabindex="-1"><span><?php echo esc_html( $word ); ?></span> <span class="fss-count"></span></button><button type="button" class="fss-remove" tabindex="-1" data-remove-word aria-label="<?php /* translators: %s: a word */ echo esc_attr( sprintf( __( 'Remove %s', 'ikes-fast-site-search' ), $word ) ); ?>"></button></span>
	<?php
};

/**
 * One set of synonyms. An empty one is the template for new ones.
 */
$show_words = static function ( array $words ) use ( $show_word ): void {
	?>
	<li class="fss-words">
		<div class="fss-box">
			<?php array_map( $show_word, $words ); ?>
			<input type="text" aria-describedby="fss-words-help" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="enter" data-1p-ignore data-lpignore="true">
		</div>
		<button type="button" class="fss-remove" data-remove-words></button>
		<p class="fss-hint" data-words-hint hidden></p>
		<p class="fss-error" role="alert" hidden></p>
	</li>
	<?php
};

/**
 * One rule about what is left out. An empty one is the template for those that are added on the page.
 */
$show_rule = static function ( array $rule ): void {
	?>
	<li data-rule="<?php echo esc_attr( $rule['rule'] ); ?>">
		<span class="fss-label"><?php echo esc_html( $rule['label'] ); ?></span>
		<span class="fss-count"><?php echo esc_html( number_format_i18n( $rule['posts'] ) ); ?></span>
		<button type="button" class="fss-remove" data-remove-rule aria-label="<?php /* translators: %s: a rule, such as "Everything in Reports" */ echo esc_attr( sprintf( __( 'Don’t leave out any more: %s', 'ikes-fast-site-search' ), $rule['label'] ) ); ?>"></button>
	</li>
	<?php
};

$most_posts = max( array( 1, ...array_column( $settings['types'], 'posts' ) ) );
?>
<div class="wrap fss" id="ikes-fast-site-search">
	<div class="fss-head">
		<div>
			<h1><?php esc_html_e( "Ike's Fast Site Search", 'ikes-fast-site-search' ); ?></h1>
			<p class="fss-status"><span data-status role="status"></span> <span data-status-more></span></p>
		</div>
		<button type="button" class="button" data-rebuild><?php esc_html_e( 'Rebuild index', 'ikes-fast-site-search' ); ?></button>
		<progress class="fss-progress" data-progress hidden aria-label="<?php esc_attr_e( 'The new index', 'ikes-fast-site-search' ); ?>"></progress>
	</div>
	<hr class="wp-header-end">
	<nav class="fss-tabs" data-tabs aria-label="<?php esc_attr_e( "Ike's Fast Site Search", 'ikes-fast-site-search' ); ?>">
		<?php foreach ( $tabs as $name => $label ) : ?>
			<a href="<?php echo esc_url( self::address( $name ) ); ?>" data-tab="<?php echo esc_attr( $name ); ?>" data-label="<?php echo esc_attr( $label ); ?>"<?php echo $name === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<details class="fss-failures" data-failures hidden>
		<summary></summary>
		<ul></ul>
	</details>
	<details class="fss-failures" data-unprinted hidden>
		<summary></summary>
		<ul></ul>
	</details>
	<noscript><p><?php esc_html_e( 'This page needs JavaScript.', 'ikes-fast-site-search' ); ?></p></noscript>

	<div class="fss-columns">
		<form class="fss-settings" data-settings novalidate autocomplete="off">
			<section aria-labelledby="fss-fields" <?php $on( 'ranking' ); ?>>
				<div class="fss-title">
					<h2 id="fss-fields"><?php esc_html_e( 'What counts most', 'ikes-fast-site-search' ); ?></h2>
					<button type="button" class="fss-quiet" data-usual-weights hidden><?php esc_html_e( 'Reset to defaults', 'ikes-fast-site-search' ); ?></button>
				</div>
				<p><?php esc_html_e( 'How much a word is worth, by where it is found. At 0, that place isn’t searched. The marks show the defaults.', 'ikes-fast-site-search' ); ?></p>
				<?php if ( $settings['has_other_weights'] ) : ?>
					<p class="fss-note"><?php esc_html_e( 'Your theme or another plugin changes these values too. The preview takes that into account.', 'ikes-fast-site-search' ); ?></p>
				<?php endif; ?>
				<div class="fss-fields" data-fields>
					<?php array_map( $show_field, $settings['fields'] ); ?>
				</div>
				<p class="fss-error" data-fields-error role="alert" hidden></p>
				<div class="fss-add">
					<button type="button" class="fss-quiet" data-add-field aria-expanded="false" aria-controls="fss-picker"><?php esc_html_e( 'Add a custom field', 'ikes-fast-site-search' ); ?></button>
					<div class="fss-picker" id="fss-picker" hidden>
						<label for="fss-picker-search"><?php esc_html_e( 'Find one by its name, or by something that’s in it', 'ikes-fast-site-search' ); ?></label>
						<button type="button" class="fss-remove fss-close" data-close-picker aria-label="<?php esc_attr_e( 'Close', 'ikes-fast-site-search' ); ?>"></button>
						<input type="text" id="fss-picker-search" role="combobox" aria-expanded="true" aria-autocomplete="list" aria-controls="fss-picker-list" aria-describedby="fss-picker-help" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="done" data-1p-ignore data-lpignore="true">
						<div class="fss-options" id="fss-picker-list" role="listbox" aria-label="<?php esc_attr_e( 'Custom fields', 'ikes-fast-site-search' ); ?>"></div>
						<div class="fss-bones" data-bones aria-hidden="true" hidden><span></span><span></span><span></span><span></span></div>
						<p data-picker-message hidden></p>
						<div class="fss-foot">
							<p class="fss-benefit" data-benefit aria-hidden="true"></p>
							<p id="fss-picker-help"><?php esc_html_e( 'Anyone can then find out what is in it, so don’t add one with private information.', 'ikes-fast-site-search' ); ?></p>
						</div>
						<p class="screen-reader-text" role="status" data-heard-fields></p>
					</div>
				</div>
			</section>

			<section aria-labelledby="fss-synonyms" <?php $on( 'ranking' ); ?>>
				<h2 id="fss-synonyms"><?php esc_html_e( 'Synonyms', 'ikes-fast-site-search' ); ?></h2>
				<p><?php esc_html_e( 'With “sofa” and “couch” on one line, whoever types one of them finds both.', 'ikes-fast-site-search' ); ?></p>
				<ul class="fss-synonyms" data-synonyms><?php array_map( $show_words, $settings['synonyms'] ); ?></ul>
				<p class="fss-legend" data-words-legend hidden><?php esc_html_e( 'The numbers show how many items each word is in.', 'ikes-fast-site-search' ); ?></p>
				<div class="fss-add"><button type="button" class="fss-quiet" data-add-words><?php esc_html_e( 'Add synonyms', 'ikes-fast-site-search' ); ?></button></div>
				<p class="screen-reader-text" id="fss-words-help"><?php esc_html_e( 'Type a comma after each word. The arrow keys go back to the words before. There, Enter changes a word and Delete removes it.', 'ikes-fast-site-search' ); ?></p>
			</section>

			<section aria-labelledby="fss-types" <?php $on( 'content' ); ?>>
				<h2 id="fss-types"><?php esc_html_e( 'What visitors can find', 'ikes-fast-site-search' ); ?></h2>
				<?php if ( $settings['has_other_contents'] ) : ?>
					<p class="fss-note"><?php esc_html_e( 'Your theme or another plugin decides this too, so less or more may be found.', 'ikes-fast-site-search' ); ?></p>
				<?php endif; ?>
				<?php if ( $settings['unknown_memberships'] ) : ?>
					<p class="fss-note"><?php /* translators: 1: a plugin, or several, 2: a filter */ echo esc_html( sprintf( __( 'This plugin can’t tell which posts are protected with %1$s. So visitors still find them by any word of their text, as they would without it. A developer can change that with the filter %2$s.', 'ikes-fast-site-search' ), wp_sprintf( '%l', $settings['unknown_memberships'] ), 'ikes_fast_site_search_members_only' ) ); ?></p>
				<?php endif; ?>
				<div class="fss-types" data-types>
					<?php foreach ( $settings['types'] as $content_type ) : ?>
						<label>
							<input type="checkbox" value="<?php echo esc_attr( $content_type['name'] ); ?>"<?php checked( $content_type['is_found'] ); ?>>
							<span class="fss-label"><?php echo esc_html( $content_type['label'] ); ?></span>
							<span class="fss-line" style="--share:<?php echo esc_attr( (string) round( $content_type['posts'] / $most_posts, 4 ) ); ?>"></span>
							<span class="fss-count"><?php echo esc_html( number_format_i18n( $content_type['posts'] ) ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<p class="fss-error" data-types-error role="alert" hidden></p>
			</section>

			<section aria-labelledby="fss-rules" <?php $on( 'content' ); ?>>
				<h2 id="fss-rules"><?php esc_html_e( 'What is left out', 'ikes-fast-site-search' ); ?></h2>
				<p><?php esc_html_e( 'Visitors don’t find these. You still do, in the admin.', 'ikes-fast-site-search' ); ?></p>
				<ul class="fss-rules" data-rules role="list">
					<?php array_map( $show_rule, $settings['rules'] ); ?>
					<li data-single>
						<span>
							<?php esc_html_e( 'Single items', 'ikes-fast-site-search' ); ?>
							<?php if ( $settings['single'] ) : ?>
								<button type="button" class="fss-quiet" data-show-single><?php esc_html_e( 'Show them', 'ikes-fast-site-search' ); ?></button>
							<?php else : ?>
								<span class="fss-more"><?php esc_html_e( 'Each one has a checkbox for it where you edit it.', 'ikes-fast-site-search' ); ?></span>
							<?php endif; ?>
						</span>
						<span class="fss-count"><?php echo esc_html( number_format_i18n( $settings['single'] ) ); ?></span>
					</li>
				</ul>
				<div class="fss-add">
					<button type="button" class="fss-quiet" data-add-rule aria-expanded="false" aria-controls="fss-builder"><?php esc_html_e( 'Leave something out', 'ikes-fast-site-search' ); ?></button>
					<div class="fss-builder" id="fss-builder" role="group" aria-label="<?php esc_attr_e( 'Leave something out', 'ikes-fast-site-search' ); ?>" hidden>
						<div class="fss-sentence">
							<select data-about aria-label="<?php esc_attr_e( 'What to leave out', 'ikes-fast-site-search' ); ?>">
								<option value="terms"><?php esc_html_e( 'Everything in', 'ikes-fast-site-search' ); ?></option>
								<option value="age"><?php esc_html_e( 'Everything older than', 'ikes-fast-site-search' ); ?></option>
								<option value="pages"><?php esc_html_e( 'A page with all below it', 'ikes-fast-site-search' ); ?></option>
							</select>
							<input type="search" data-for="terms" data-narrow aria-label="<?php esc_attr_e( 'Find a category by its name', 'ikes-fast-site-search' ); ?>" placeholder="<?php esc_attr_e( 'Find by name', 'ikes-fast-site-search' ); ?>" autocomplete="off" spellcheck="false" hidden>
							<select data-for="terms" data-choices aria-label="<?php esc_attr_e( 'Category', 'ikes-fast-site-search' ); ?>"></select>
							<select data-for="age" data-years aria-label="<?php esc_attr_e( 'Age', 'ikes-fast-site-search' ); ?>" hidden>
								<option value="1"><?php esc_html_e( 'a year', 'ikes-fast-site-search' ); ?></option>
								<?php foreach ( array( 2, 3, 4 ) as $years ) : ?>
									<option value="<?php echo esc_attr( (string) $years ); ?>"<?php selected( $years, 2 ); ?>><?php /* translators: %s: number of years */ echo esc_html( sprintf( _n( '%s year', '%s years', $years, 'ikes-fast-site-search' ), number_format_i18n( $years ) ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<select data-for="age" data-type aria-label="<?php esc_attr_e( 'Kind', 'ikes-fast-site-search' ); ?>" hidden>
								<?php foreach ( $settings['types'] as $content_type ) : ?>
									<option value="<?php echo esc_attr( $content_type['name'] ); ?>"><?php echo esc_html( $content_type['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<input type="search" data-for="pages" data-narrow aria-label="<?php esc_attr_e( 'Find a page by its title', 'ikes-fast-site-search' ); ?>" placeholder="<?php esc_attr_e( 'Find by title', 'ikes-fast-site-search' ); ?>" autocomplete="off" spellcheck="false" hidden>
							<select data-for="pages" data-choices aria-label="<?php esc_attr_e( 'Page', 'ikes-fast-site-search' ); ?>" hidden></select>
						</div>
						<div class="fss-ends">
							<p role="status" data-would></p>
							<button type="button" class="fss-quiet" data-cancel-rule><?php esc_html_e( 'Cancel', 'ikes-fast-site-search' ); ?></button>
							<button type="button" class="button" data-take-rule><?php esc_html_e( 'Leave out', 'ikes-fast-site-search' ); ?></button>
						</div>
					</div>
				</div>
			</section>

			<div class="fss-bar" data-bar inert>
				<div>
					<p role="status" data-bar-text></p>
					<p class="fss-more" data-bar-more></p>
				</div>
				<div class="fss-buttons">
					<button type="button" class="fss-quiet" data-undo hidden aria-keyshortcuts="Control+Z Meta+Z"><?php esc_html_e( 'Undo', 'ikes-fast-site-search' ); ?></button>
					<button type="button" class="button" data-discard><?php esc_html_e( 'Discard', 'ikes-fast-site-search' ); ?></button>
					<button type="button" class="button button-primary" data-save aria-keyshortcuts="Control+S Meta+S"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8.5 6.5 12 13 4.5" pathLength="1"/></svg><span data-save-text><?php esc_html_e( 'Save changes', 'ikes-fast-site-search' ); ?></span></button>
				</div>
			</div>
		</form>

		<aside class="fss-preview" data-preview aria-labelledby="fss-preview-label">
			<form role="search" autocomplete="off">
				<label for="fss-search" id="fss-preview-label"><?php esc_html_e( 'Try a search', 'ikes-fast-site-search' ); ?></label>
				<input type="search" id="fss-search" value="<?php echo esc_attr( $settings['search'] ); ?>" autocomplete="off" spellcheck="false" enterkeyhint="search">
			</form>
			<p class="fss-speed" data-speed hidden><span class="fss-ms"></span> <abbr title="<?php esc_attr_e( 'milliseconds', 'ikes-fast-site-search' ); ?>">ms</abbr> <span class="fss-total" role="status"></span></p>
			<div class="fss-answer">
				<p class="fss-message" data-message role="status" hidden></p>
				<div class="fss-searches" data-searches hidden>
					<?php foreach ( $settings['searches'] as $word ) : ?>
						<button type="button"><?php echo esc_html( $word ); ?></button>
					<?php endforeach; ?>
				</div>
				<div class="fss-list">
					<ol class="fss-results" data-results></ol>
					<ul class="fss-results fss-gone" data-gone inert aria-hidden="true"></ul>
				</div>
			</div>
			<p class="fss-legend" data-legend hidden><?php esc_html_e( 'The lines show how well each result fits, and what each field adds to that. The arrows compare this with what visitors see now.', 'ikes-fast-site-search' ); ?></p>
			<p class="screen-reader-text" role="status" data-heard></p>
		</aside>
	</div>

	<template data-field-template>
		<?php
		$show_field(
			array(
				'name'      => '',
				'label'     => '',
				'weight'    => 1,
				'usual'     => 1,
				'is_custom' => true,
			)
		);
		?>
	</template>
	<template data-words-template><?php $show_words( array() ); ?></template>
	<template data-word-template><?php $show_word( '' ); ?></template>
	<template data-rule-template>
		<?php
		$show_rule(
			array(
				'rule'  => '',
				'label' => '',
				'posts' => 0,
			)
		);
		?>
	</template>
	<template data-option-template>
		<div class="fss-option" role="option" aria-selected="false">
			<span class="fss-look" aria-hidden="true"></span>
			<span class="fss-label"></span>
			<span class="fss-samples"></span>
			<span class="fss-share"><span></span><span class="fss-line" aria-hidden="true"></span></span>
			<code class="fss-key"></code>
			<span class="fss-added" hidden><?php esc_html_e( 'Added', 'ikes-fast-site-search' ); ?></span>
		</div>
	</template>
</div>
