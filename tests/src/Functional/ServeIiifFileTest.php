<?php

namespace Drupal\Tests\serve_iiif_file\Functional;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests /node/{book_node}/book-manifest-pregen.
 *
 * The content model is the one on the sites: a repository item lists its
 * media in field_islandora_object_media, and the media item whose
 * field_media_use holds the "IIIF Manifest" term has the pre-generated
 * manifest in field_media_file.
 *
 * @group serve_iiif_file
 */
#[RunTestsInSeparateProcesses]
class ServeIiifFileTest extends BrowserTestBase {

  use EntityReferenceFieldCreationTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'image',
    'media',
    'node',
    'taxonomy',
    'serve_iiif_file',
  ];

  /**
   * Media use terms keyed by name.
   *
   * @var \Drupal\taxonomy\TermInterface[]
   */
  protected array $uses = [];

  /**
   * A manifest, as JSON.
   *
   * @var string
   */
  protected string $manifest = '{"@context":"http://iiif.io/api/presentation/2/context.json","label":"A book"}';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    Vocabulary::create(['vid' => 'islandora_media_use', 'name' => 'Use'])
      ->save();
    foreach (['Original File', 'Service File', 'IIIF Manifest'] as $name) {
      $this->uses[$name] = Term::create([
        'vid' => 'islandora_media_use',
        'name' => $name,
      ]);
      $this->uses[$name]->save();
    }

    // A file media type with field_media_file and field_media_use.
    $this->createMediaType('file', ['id' => 'file', 'label' => 'File']);
    $this->createEntityReferenceField('media', 'file', 'field_media_use',
      'Media use', 'taxonomy_term', 'default', [],
      FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    // An image media type without field_media_use.
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);

    NodeType::create(['type' => 'islandora_object', 'name' => 'Item'])
      ->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->createEntityReferenceField('node', 'islandora_object',
      'field_islandora_object_media', 'Media', 'media', 'default', [],
      FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);

    // Visitors can view published content and media, as on the sites.
    user_role_grant_permissions(RoleInterface::ANONYMOUS_ID,
      ['access content', 'view media']);
  }

  /**
   * Creates a file media item.
   *
   * @param string[] $uses
   *   Names of its media use terms.
   * @param string|null $contents
   *   The file contents, or NULL for a media item without a file.
   * @param string $scheme
   *   The stream wrapper scheme of the file.
   * @param bool $published
   *   Whether the media item is published.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media item.
   */
  protected function createMediaItem(array $uses, ?string $contents = NULL, string $scheme = 'public', bool $published = TRUE): MediaInterface {
    $values = [
      'bundle' => 'file',
      'name' => implode(', ', $uses) ?: 'No use',
      'status' => $published,
      'field_media_use' => array_map(fn($use) => [
        'target_id' => $this->uses[$use]->id(),
      ], $uses),
    ];
    if ($contents !== NULL) {
      $uri = $scheme . '://manifest-' . $this->randomMachineName() . '.json';
      file_put_contents($uri, $contents);
      $file = File::create(['uri' => $uri, 'status' => 1]);
      $file->save();
      $values['field_media_file'] = $file->id();
    }
    $media = Media::create($values);
    $media->save();
    return $media;
  }

  /**
   * Creates a repository item with media.
   *
   * @param array $media
   *   Media items or media IDs.
   * @param bool $published
   *   Whether the item is published.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved item.
   */
  protected function createBook(array $media, bool $published = TRUE): NodeInterface {
    $node = Node::create([
      'type' => 'islandora_object',
      'title' => 'A book',
      'status' => $published,
      'field_islandora_object_media' => array_map(fn($item) => [
        'target_id' => is_object($item) ? $item->id() : $item,
      ], $media),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Requests the manifest of a node and checks the response is JSON.
   *
   * @param \Drupal\node\NodeInterface|string|int $node
   *   The node, or the raw path segment to put in the URL.
   * @param int $status
   *   The expected status code.
   *
   * @return string
   *   The response body.
   */
  protected function getManifest($node, int $status = 200): string {
    $id = $node instanceof NodeInterface ? $node->id() : $node;
    $this->drupalGet('node/' . $id . '/book-manifest-pregen');
    $this->assertSession()->statusCodeEquals($status);
    if ($status === 200) {
      $this->assertSession()->responseHeaderEquals('Content-Type',
        'application/json');
    }
    return $this->getSession()->getPage()->getContent();
  }

  /**
   * The manifest media item's file is returned as JSON.
   */
  public function testServesManifest(): void {
    $original = $this->createMediaItem(['Original File'], '{"not":"this"}');
    $manifest = $this->createMediaItem(['Service File', 'IIIF Manifest'],
      $this->manifest);
    $book = $this->createBook([$original, $manifest]);

    $this->assertSame($this->manifest, $this->getManifest($book));

    // The first manifest media item wins.
    $second = $this->createMediaItem(['IIIF Manifest'], '{"second":1}');
    $book->set('field_islandora_object_media', [
      $original->id(),
      $manifest->id(),
      $second->id(),
    ])->save();
    $this->assertSame($this->manifest, $this->getManifest($book));

    // A changed file is served on the next request (nothing is cached).
    file_put_contents($manifest->get('field_media_file')->entity->getFileUri(),
      '{"changed":true}');
    $this->assertSame('{"changed":true}', $this->getManifest($book));
  }

  /**
   * A manifest in the private file system is served the same way.
   */
  public function testPrivateFile(): void {
    $manifest = $this->createMediaItem(['IIIF Manifest'], $this->manifest,
      'private');
    $book = $this->createBook([$manifest]);
    $this->assertSame($this->manifest, $this->getManifest($book));
  }

  /**
   * Items without a manifest get an empty JSON object.
   */
  public function testNoManifest(): void {
    $this->assertSame('{}', $this->getManifest($this->createBook([])));

    $original = $this->createMediaItem(['Original File'], '{"not":"this"}');
    $no_use = $this->createMediaItem([], '{"not":"this"}');
    $this->assertSame('{}',
      $this->getManifest($this->createBook([$original, $no_use])));
  }

  /**
   * A node of a type without field_islandora_object_media gets "{}".
   */
  public function testNodeWithoutMediaField(): void {
    $page = Node::create(['type' => 'page', 'title' => 'A page']);
    $page->save();
    $this->assertSame('{}', $this->getManifest($page));
  }

  /**
   * Deleted media, media without field_media_use and deleted terms.
   */
  public function testBrokenMediaReferences(): void {
    $gone = $this->createMediaItem(['Original File'], '{"not":"this"}');
    $image = Media::create(['bundle' => 'image', 'name' => 'An image']);
    $image->save();
    $old_use = $this->createMediaItem(['Service File'], '{"not":"this"}');
    $manifest = $this->createMediaItem(['IIIF Manifest'], $this->manifest);
    $book = $this->createBook([$gone, $image, $old_use, $manifest]);
    $gone->delete();
    $this->uses['Service File']->delete();

    $this->assertSame($this->manifest, $this->getManifest($book));
  }

  /**
   * A manifest media item without a readable file gets "{}".
   */
  public function testMissingFile(): void {
    // No file at all.
    $empty = $this->createMediaItem(['IIIF Manifest']);
    $this->assertSame('{}', $this->getManifest($this->createBook([$empty])));

    // A file entity that was deleted.
    $deleted = $this->createMediaItem(['IIIF Manifest'], $this->manifest);
    $deleted->get('field_media_file')->entity->delete();
    $this->assertSame('{}',
      $this->getManifest($this->createBook([$deleted])));

    // A file entity whose file is gone from disk.
    $lost = $this->createMediaItem(['IIIF Manifest'], $this->manifest);
    unlink($lost->get('field_media_file')->entity->getFileUri());
    $this->assertSame('{}', $this->getManifest($this->createBook([$lost])));
  }

  /**
   * Unknown, malformed and traversal-like node IDs are not found.
   */
  public function testInvalidNodeIds(): void {
    $this->getManifest(987654, 404);
    $this->getManifest('abc', 404);
    $this->getManifest('1%20OR%201%3D1', 404);
    $this->getManifest('..%2F..%2F..%2Fetc%2Fpasswd', 404);
    $this->getManifest('-1', 404);
  }

  /**
   * Visitors need "access content".
   */
  public function testPermission(): void {
    $manifest = $this->createMediaItem(['IIIF Manifest'], $this->manifest);
    $book = $this->createBook([$manifest]);
    Role::load(RoleInterface::ANONYMOUS_ID)
      ->revokePermission('access content')
      ->save();
    $body = $this->getManifest($book, 403);
    $this->assertStringNotContainsString('A book', $body);
  }

  /**
   * An unpublished item's manifest is only served to those who may view it.
   */
  public function testUnpublishedNode(): void {
    $manifest = $this->createMediaItem(['IIIF Manifest'], $this->manifest);
    $book = $this->createBook([$manifest], FALSE);
    $body = $this->getManifest($book, 403);
    $this->assertStringNotContainsString('iiif.io', $body);

    $this->drupalLogin($this->drupalCreateUser(['access content']));
    $this->getManifest($book, 403);

    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'bypass node access',
      'view media',
    ]));
    $this->assertSame($this->manifest, $this->getManifest($book));
  }

  /**
   * An unpublished manifest media item is only used for those who may view it.
   */
  public function testUnpublishedMedia(): void {
    $manifest = $this->createMediaItem(['IIIF Manifest'], $this->manifest,
      'private', FALSE);
    $book = $this->createBook([$manifest]);
    $this->assertSame('{}', $this->getManifest($book));

    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'view media',
      'administer media',
    ]));
    $this->assertSame($this->manifest, $this->getManifest($book));
  }

}
