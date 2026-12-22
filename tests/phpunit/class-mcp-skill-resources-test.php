<?php

namespace WPElevator\Agent_Pilot_Tests;

use WPElevator\Agent_Pilot\MCP\Json_Rpc;
use WPElevator\Agent_Pilot\MCP\Skill_Resources;
use WPElevator\Agent_Pilot\Plugin;
use WPElevator\Agent_Pilot\Skill_Post;

require_once __DIR__ . '/class-mcp-test-case.php';

class MCP_Skill_Resources_Test extends MCP_Test_Case {

	public function set_up() {
		parent::set_up();

		Plugin::action_register_post_type();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function test_the_extension_is_advertised_with_directory_reads() {
		$capabilities = $this->post( $this->as_modern( $this->message( 'server/discover' ) ) )->get_data()['result']['capabilities'];

		$this->assertTrue( $capabilities['extensions'][ Skill_Resources::EXTENSION ]['directoryRead'], 'A client may only read directories when the server declares that it can.' );
	}

	public function test_a_listed_entry_matches_what_each_read_returns() {
		$this->create_skill( 'code-review' );

		$result = $this->call( 'skills/list' )['result'];
		$entry = $result['skills'][0];

		$this->assertSame( 'complete', $result['resultType'], 'A current revision result says how complete it is.' );
		$this->assertSame( 0, $result['ttlMs'], 'The extension requires a freshness hint.' );
		$this->assertSame( 'private', $result['cacheScope'], 'The extension requires a cache scope, and results depend on the caller.' );
		$this->assertSame( 'skill://code-review/SKILL.md', $entry['uri'], 'A skill is identified by the URI of its SKILL.md.' );
		$this->assertSame(
			[
				'name' => 'code-review',
				'description' => 'Review code.',
			],
			$entry['frontmatter'],
			'An absent compatibility should be left out rather than published empty.'
		);
		$this->assertSame(
			[ 'skill://code-review/SKILL.md', 'skill://code-review/scripts/run.sh' ],
			wp_list_pluck( $entry['resources'], 'uri' ),
			'The manifest should name every file of the skill.'
		);

		foreach ( $entry['resources'] as $resource ) {
			$text = $this->call( 'resources/read', [ 'uri' => $resource['uri'] ] )['result']['contents'][0]['text'];

			$this->assertSame( 'sha256:' . hash( 'sha256', $text ), $resource['digest'], 'A host rejects a file whose digest differs from its entry.' );
			$this->assertSame( strlen( $text ), $resource['size'], 'A host rejects a file whose size differs from its entry.' );
		}
	}

	public function test_an_unpublished_skill_is_served_by_uri_but_not_listed() {
		$this->create_skill( 'draft-skill', [ 'post_status' => 'draft' ] );

		$this->assertSame( [], $this->call( 'skills/list' )['result']['skills'], 'A draft should not be offered to a model on its own.' );
		$this->assertSame( 'draft-skill', $this->call( 'skills/get', [ 'uri' => 'skill://draft-skill/SKILL.md' ] )['result']['skill']['frontmatter']['name'], 'A caller who may read a draft can load it by URI.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		foreach ( [ 'skills/get', 'resources/read', 'resources/directory/read' ] as $method ) {
			$uri = 'resources/directory/read' === $method ? 'skill://draft-skill' : 'skill://draft-skill/SKILL.md';

			$this->assertSame( Json_Rpc::INVALID_PARAMS, $this->call( $method, [ 'uri' => $uri ] )['error']['code'], "A caller who may not read a draft should not reach it through {$method}." );
		}
	}

	public function test_a_skill_that_breaks_the_specification_is_not_served() {
		$skill_id = $this->create_skill( 'no-description', [ 'post_excerpt' => '' ] );

		$this->assertSame( [], $this->call( 'skills/list' )['result']['skills'], 'A host rejects a skill without a description.' );
		$this->assertSame( Json_Rpc::INVALID_PARAMS, $this->call( 'skills/get', [ 'uri' => 'skill://no-description/SKILL.md' ] )['error']['code'], 'A skill that cannot be listed cannot be loaded by URI either.' );
		$this->assertCount( 1, Skill_Post::from_post_id( $skill_id )->get_errors(), 'The author should be told why.' );
	}

	public function test_a_name_outside_the_specification_is_an_error() {
		foreach ( [ 'under_score', str_repeat( 'a', 65 ) ] as $name ) {
			$skill = Skill_Post::from_post_id( $this->create_skill( $name ) );

			$this->assertNotEmpty( $skill->get_errors(), "The name {$name} is not a valid skill name." );
		}

		$this->assertSame( [], $this->call( 'skills/list' )['result']['skills'], 'None of them should be listed.' );
	}

	public function test_a_directory_lists_only_its_direct_children() {
		$this->create_skill( 'code-review' );

		$root = $this->call( 'resources/directory/read', [ 'uri' => 'skill://code-review' ] )['result'];
		$scripts = $this->call( 'resources/directory/read', [ 'uri' => 'skill://code-review/scripts' ] )['result'];

		$this->assertSame( [ 'skill://code-review/SKILL.md', 'skill://code-review/scripts' ], wp_list_pluck( $root['resources'], 'uri' ), 'A directory read is not recursive.' );
		$this->assertSame( 'code-review', $root['resources'][0]['name'], 'The SKILL.md resource is named after the skill.' );
		$this->assertSame( 'inode/directory', $root['resources'][1]['mimeType'], 'A child directory is marked as one.' );
		$this->assertSame( [ 'skill://code-review/scripts/run.sh' ], wp_list_pluck( $scripts['resources'], 'uri' ), 'A child directory lists its own files.' );
		$this->assertSame( 0, $scripts['ttlMs'], 'The extension requires a freshness hint here too.' );
	}

	public function test_what_is_not_a_directory_or_a_skill_is_an_invalid_params_error() {
		$this->create_skill( 'code-review' );

		$requests = [
			[ 'resources/directory/read', 'skill://code-review/SKILL.md' ],
			[ 'resources/directory/read', 'skill://code-review/' ],
			[ 'resources/directory/read', 'skill://code-review/nothing' ],
			[ 'resources/read', 'skill://code-review' ],
			[ 'resources/read', 'skill://code-review/nothing.md' ],
			[ 'skills/get', 'skill://code-review/scripts/run.sh' ],
			[ 'skills/get', 'skill://unknown/SKILL.md' ],
		];

		foreach ( $requests as list( $method, $uri ) ) {
			$this->assertSame( Json_Rpc::INVALID_PARAMS, $this->call( $method, [ 'uri' => $uri ] )['error']['code'], "{$method} should refuse {$uri}." );
		}
	}

	public function test_text_that_is_not_utf_8_is_read_as_a_blob() {
		$upload = wp_upload_bits( 'agent-pilot-latin.txt', null, "caf\xe9" );
		$attachment_id = self::factory()->attachment->create_object( $upload['file'], 0, [ 'post_mime_type' => 'text/plain' ] );

		$this->create_skill(
			'latin',
			[
				'post_content' => sprintf( '<!-- wp:agent-pilot/agent-skill-asset {"attachmentId":%d,"fileName":"latin.txt"} --><div></div><!-- /wp:agent-pilot/agent-skill-asset -->', $attachment_id ),
			]
		);

		$contents = $this->call( 'resources/read', [ 'uri' => 'skill://latin/assets/latin.txt' ] )['result']['contents'][0];

		$this->assertSame( "caf\xe9", base64_decode( $contents['blob'] ), 'JSON cannot carry these bytes as text without altering them.' );
	}

	private function call( string $method, array $params = [] ): array {
		return $this->post( $this->as_modern( $this->message( $method, $params ) ) )->get_data();
	}

	private function create_skill( string $name, array $args = [] ): int {
		return self::factory()->post->create(
			array_merge(
				[
					'post_type' => Plugin::POST_TYPE_AGENT_SKILL,
					'post_name' => $name,
					'post_status' => 'publish',
					'post_excerpt' => 'Review code.',
					'post_content' => '<!-- wp:agent-pilot/agent-skill-script {"fileName":"run.sh"} --><div><pre><code>echo ok</code></pre></div><!-- /wp:agent-pilot/agent-skill-script -->',
				],
				$args
			)
		);
	}
}
