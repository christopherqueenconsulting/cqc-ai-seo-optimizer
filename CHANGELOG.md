# Changelog

## [1.8.2](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/compare/v1.8.1...v1.8.2) (2026-12-15)


### Bug Fixes

* harden live writes, error retries, run controls and admin AJAX ([#51](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/51)) ([0a8a129](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/commit/0a8a12992370c04fbad22982a67379a8b9d7c3d4))
* keep the batch lock for the whole batch when posts are slow ([#49](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/49)) ([409d16f](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/commit/409d16fff305b0cdcbcc27b445b393e441d619f1)), closes [#13](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/13)
* refuse a pending change when the post was edited after the draft ([#50](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/50)) ([2483af5](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/commit/2483af5e8e409da21f223e3c1e89f004c46dc43c)), closes [#18](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/18)

## [1.8.1](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/compare/v1.8.0...v1.8.1) (2026-12-05)


### Bug Fixes

* point links at the renamed repository cqc-ai-seo-optimizer ([#40](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/40)) ([42f56cf](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/commit/42f56cf066053532ac0520d04e0e6ec2d18b89fd))

## [1.8.0](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/compare/v1.7.0...v1.8.0) (2026-12-05)


### Features

* add WordPress AI (Connectors) provider via wp_ai_client_prompt() ([#36](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/36)) ([15ffb81](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/15ffb81bb09a549ac934d5ca2954a2310d13cac2))

## [1.7.0](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/compare/v1.6.0...v1.7.0) (2026-12-04)


### Features

* prepare CQC AI SEO Optimizer for the WordPress.org directory ([#29](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/29)) ([316148b](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/316148b07a4fad2ddb2f129044000dad0daf94ef))


### Bug Fixes

* build bulk log row with DOM nodes and return plain-text titles ([#30](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/30)) ([0573e94](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/0573e94f1b2ea06c88c398d5a014256ae3ef15dc))
* skip non-viewable post types when selecting candidates ([#26](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/26)) ([83b7610](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/83b76108f47a7bb32477317f21d7ab21f7038c0e)), closes [#22](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/22)

## [1.6.0](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/compare/v1.5.0...v1.6.0) (2026-12-04)


### Features

* guard generated copy against AI-style phrases ([#11](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/11)) ([2dd8038](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/2dd8038f604604ab08f945b08afc97507cf15c93))


### Bug Fixes

* keep private posts away from the LLM; show run state once ([#21](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/21)) ([d5635ca](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/d5635ca9e05c80c80344e3e6d627e667705d0d61))
* no body rewrite for truncated posts; keep settings for hidden rows ([#17](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/17)) ([8e35bab](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/8e35bab13157ebda41d638fd8ba023edb0e96d6c))
* store the post-write hash so live-written posts are not reprocessed ([#19](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/issues/19)) ([fcb59f4](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/commit/fcb59f4f1cc8cfcf8af5e4954f1357996eb9e81b))
