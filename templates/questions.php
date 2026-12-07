<?php
/**
 * Product questions and answers (RC-122). No structured data is printed here on purpose.
 *
 * Override: copy to {theme}/review-captain/questions.php. Keep the nonce, hidden fields and the
 * honeypot unchanged.
 *
 * @package ReviewCaptain
 *
 * @var array<string, mixed> $rc Data (see QuestionHandler::shortcode()).
 */

defined( 'ABSPATH' ) || exit;

$rc_id      = (string) $rc['id'];
$rc_errors  = (array) $rc['errors'];
$rc_values  = (array) ( $rc['values'] ?? array() );
$rc_q_err   = static function ( string $field ) use ( $rc, $rc_errors ): string {
	foreach ( $rc_errors as $code => $message ) {
		if ( ( $rc['error_fields'][ $code ] ?? '' ) === $field ) {
			return (string) $message;
		}
	}
	return '';
};
$rc_q_attrs = static function ( string $field, string $extra = '' ) use ( $rc_id, $rc_q_err ): string {
	$error = '' !== $rc_q_err( $field );
	$ids   = array_filter( array( $extra, $error ? $rc_id . '-' . $field . '-error' : '' ) );
	return ( $ids ? ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"' : '' ) . ' aria-invalid="' . ( $error ? 'true' : 'false' ) . '"';
};
$rc_q_error = static function ( string $field ) use ( $rc_id, $rc_q_err ): void {
	if ( '' !== $rc_q_err( $field ) ) {
		echo '<span class="rc-form__error" id="' . esc_attr( $rc_id . '-' . $field . '-error' ) . '">' . esc_html( $rc_q_err( $field ) ) . '</span>';
	}
};
?>
<section class="rc-qa" id="<?php echo esc_attr( $rc_id ); ?>" aria-labelledby="<?php echo esc_attr( $rc_id . '-title' ); ?>">
	<h2 class="rc-qa__title" id="<?php echo esc_attr( $rc_id . '-title' ); ?>"><?php esc_html_e( 'Questions and answers', 'review-captain' ); ?></h2>
	<?php if ( '' !== $rc['success'] ) : ?>
		<p class="rc-form__notice rc-form__notice--success" role="status"><?php echo esc_html( $rc['success'] ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $rc['items'] ) ) : ?>
		<ul class="rc-qa__list">
			<?php foreach ( $rc['items'] as $rc_item ) : ?>
				<li class="rc-qa__item">
					<p class="rc-qa__question"><span class="rc-qa__label"><?php esc_html_e( 'Question:', 'review-captain' ); ?></span> <?php echo esc_html( $rc_item['question'] ); ?></p>
					<p class="rc-qa__author"><?php echo esc_html( $rc_item['author'] ); ?></p>
					<?php if ( '' !== $rc_item['answer'] ) : ?>
						<p class="rc-qa__answer"><span class="rc-qa__label"><?php esc_html_e( 'Answer from the vendor:', 'review-captain' ); ?></span> <?php echo esc_html( $rc_item['answer'] ); ?></p>
					<?php else : ?>
						<p class="rc-qa__answer rc-qa__answer--open"><?php esc_html_e( 'Not answered yet.', 'review-captain' ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( ! empty( $rc['prev_url'] ) || ! empty( $rc['next_url'] ) ) : ?>
			<nav class="rc-pagination rc-qa__pagination" aria-label="<?php esc_attr_e( 'More questions', 'review-captain' ); ?>">
				<?php if ( ! empty( $rc['prev_url'] ) ) : ?>
					<a class="rc-pagination__prev" href="<?php echo esc_url( (string) $rc['prev_url'] ); ?>"><?php esc_html_e( 'Newer questions', 'review-captain' ); ?></a>
				<?php endif; ?>
				<?php if ( ! empty( $rc['next_url'] ) ) : ?>
					<a class="rc-pagination__next" href="<?php echo esc_url( (string) $rc['next_url'] ); ?>"><?php esc_html_e( 'More questions', 'review-captain' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php else : ?>
		<p class="rc-empty"><?php esc_html_e( 'No questions have been asked about this product yet.', 'review-captain' ); ?></p>
	<?php endif; ?>

	<?php if ( $rc_errors ) : ?>
		<div class="rc-form__error rc-form__errors" id="<?php echo esc_attr( $rc_id . '-errors' ); ?>" role="alert" tabindex="-1" autofocus>
			<ul>
				<?php foreach ( $rc_errors as $rc_message ) : ?>
					<li><?php echo esc_html( $rc_message ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>
	<form class="rc-form__form rc-qa__form" method="post" action="<?php echo esc_url( $rc['action'] ); ?>" novalidate>
		<?php wp_nonce_field( $rc['nonce_action'], $rc['nonce_name'], false ); ?>
		<?php foreach ( $rc['hidden'] as $rc_name => $rc_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $rc_name ); ?>" value="<?php echo esc_attr( $rc_value ); ?>" />
		<?php endforeach; ?>
		<p class="rc-form__field">
			<label for="<?php echo esc_attr( $rc_id . '-question' ); ?>"><?php esc_html_e( 'Your question about the product', 'review-captain' ); ?> <span class="rc-form__required"><?php esc_html_e( '(required)', 'review-captain' ); ?></span></label>
			<textarea id="<?php echo esc_attr( $rc_id . '-question' ); ?>" name="rc_question" rows="3" required maxlength="<?php echo esc_attr( (string) $rc['max_length'] ); ?>"<?php echo $rc_q_attrs( 'question' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in closure. ?>><?php echo esc_textarea( (string) ( $rc_values['question'] ?? '' ) ); ?></textarea>
			<?php $rc_q_error( 'question' ); ?>
		</p>
		<p class="rc-form__field">
			<label for="<?php echo esc_attr( $rc_id . '-name' ); ?>"><?php esc_html_e( 'Name (will be published)', 'review-captain' ); ?> <span class="rc-form__required"><?php esc_html_e( '(required)', 'review-captain' ); ?></span></label>
			<input type="text" id="<?php echo esc_attr( $rc_id . '-name' ); ?>" name="rc_name" required maxlength="100" autocomplete="name" value="<?php echo esc_attr( (string) ( $rc_values['name'] ?? '' ) ); ?>"<?php echo $rc_q_attrs( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in closure. ?> />
			<?php $rc_q_error( 'name' ); ?>
		</p>
		<p class="rc-form__field">
			<label for="<?php echo esc_attr( $rc_id . '-email' ); ?>"><?php esc_html_e( 'Email address (optional, never published)', 'review-captain' ); ?></label>
			<input type="email" id="<?php echo esc_attr( $rc_id . '-email' ); ?>" name="rc_email" maxlength="191" autocomplete="email"<?php echo $rc_q_attrs( 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in closure. ?> />
			<?php $rc_q_error( 'email' ); ?>
		</p>
		<?php if ( $rc['honeypot'] ) : ?>
			<p class="rc-form__hp" aria-hidden="true">
				<label for="<?php echo esc_attr( $rc_id . '-hp' ); ?>"><?php esc_html_e( 'Please leave this field empty', 'review-captain' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $rc_id . '-hp' ); ?>" name="<?php echo esc_attr( $rc['honeypot_name'] ); ?>" value="" tabindex="-1" autocomplete="off" />
			</p>
		<?php endif; ?>
		<p class="rc-form__field rc-form__field--consent">
			<label>
				<input type="checkbox" name="rc_consent" value="1"<?php echo $rc['require_consent'] ? ' required' : ''; ?><?php echo $rc_q_attrs( 'consent' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in closure. ?> />
				<?php esc_html_e( 'I consent to my question being published with my name on this website. I can withdraw my consent at any time.', 'review-captain' ); ?>
				<?php if ( $rc['require_consent'] ) : ?>
					<span class="rc-form__required"><?php esc_html_e( '(required)', 'review-captain' ); ?></span>
				<?php endif; ?>
			</label>
			<?php $rc_q_error( 'consent' ); ?>
		</p>
		<?php if ( ! empty( $rc['pow'] ) ) : ?>
			<?php echo $rc['pow']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in PowCaptcha::field() (SET-RC-11). ?>
		<?php endif; ?>
		<p class="rc-form__actions">
			<button type="submit" class="rc-form__submit"><?php esc_html_e( 'Submit question', 'review-captain' ); ?></button>
		</p>
	</form>
</section>
