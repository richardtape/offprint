#!/bin/bash
# CI only (.github/workflows/ci.yml runs it first in each job): puts PHP 8.5 from ppa:ondrej/php first on the runner.
# Ubuntu's own PHP is a release whose HTML parser is older than the standard browsers follow (it moves a div out of a
# select), and the checks refuse to run on such a parser (lib/html.php, offprint_html_parser_problem). The PPA follows
# PHP's own releases. It has no packages for Ubuntu 26.04 yet, so the jobs run on 24.04 until it does.
set -euo pipefail

sudo add-apt-repository -y ppa:ondrej/php
sudo apt-get update -q
sudo apt-get install -y -q php8.5-cli php8.5-xml php8.5-mbstring php8.5-curl php8.5-zip
sudo update-alternatives --set php /usr/bin/php8.5
php -v

# The checks' own test of the parser: a PHP that fails it fails here, once and by name, not in every suite after.
php -r 'require "lib/html.php"; $p = offprint_html_parser_problem(); if ("" !== $p) { fwrite(STDERR, "$p\n"); exit(1); } echo "This PHP reads HTML as browsers do.\n";'
