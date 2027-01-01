.PHONY: lint phpcs test

lint:
	find library tests run.php -name '*.php' -print0 | xargs -0 -n1 php -l
phpcs:
	vendor/bin/phpcs
test:
	vendor/bin/phpunit
