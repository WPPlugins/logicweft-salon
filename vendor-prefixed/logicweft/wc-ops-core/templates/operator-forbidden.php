<?php
/**
 * The page a signed-in user without a staff capability gets at the app URL (403).
 *
 * @package WcOpsCore
 *
 * @var array{lang: string, dir: string, strings: \LogicWeft\Salon\Vendor\WcOpsCore\Operator\ShellStrings, theme_color: string, logout_url: string} $wc_ops_core_shell
 */

defined( 'ABSPATH' ) || exit;

?>
<!doctype html>
<html lang="<?php echo esc_attr( $wc_ops_core_shell['lang'] ); ?>" dir="<?php echo esc_attr( $wc_ops_core_shell['dir'] ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $wc_ops_core_shell['strings']->forbidden_title ); ?></title>
</head>
<body>
<h1><?php echo esc_html( $wc_ops_core_shell['strings']->forbidden_title ); ?></h1>
<p><?php echo esc_html( $wc_ops_core_shell['strings']->forbidden_text ); ?></p>
<p><a href="<?php echo esc_url( $wc_ops_core_shell['logout_url'] ); ?>"><?php echo esc_html( $wc_ops_core_shell['strings']->forbidden_link ); ?></a></p>
</body>
</html>
