<?php

namespace CatFolders\Internals;

use CatFolders\Models\FolderModel;
use CatFolders\Classes\Helpers;

use CatFolders\Core\Base;

class WPMedia extends Base {
	public function __construct() {
		parent::initialize();

		$this->loadModules(
			array(
				'MediaMeta',
			)
		);

		add_filter( 'media_library_infinite_scrolling', '__return_true' );
		add_filter( 'ajax_query_attachments_args', array( $this, 'ajaxQueryAttachmentsArgs' ), 20 );
		add_filter( 'mla_media_modal_query_final_terms', array( $this, 'ajaxQueryAttachmentsArgs' ), 20 );
		add_filter( 'restrict_manage_posts', array( $this, 'restrictManagePosts' ) );
		add_filter( 'posts_clauses', array( $this, 'postsClauses' ), 10, 2 );

		add_action( 'add_attachment', array( $this, 'addAttachment' ) );
		add_action( 'delete_attachment', array( $this, 'deleteAttachment' ) );
		add_action( 'pre-upload-ui', array( $this, 'preUploadUi' ) );

		add_filter( 'rest_prepare_attachment', array( $this, 'restPrepareAttachment' ), 10, 3);
		add_action( 'attachment_fields_to_edit', array( $this, 'attachment_fields_to_edit' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'attachment_fields_to_save' ), 10, 2 );
	}

	public function ajaxQueryAttachmentsArgs( $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['query']['catf'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$query['catf'] = Helpers::sanitize_intval_array( $_REQUEST['query']['catf'] );
		}
		return $query;
	}

	public function loadModules( $modules ) {
		foreach ( $modules as $module ) {
			$module_class = __NAMESPACE__ . "\\Modules\\{$module}";
			$module_obj   = $module_class::instance();
		}
	}

	public function preUploadUi() {
		?>
<div class="catf-upload-inline">
	<label for="catf"><?php esc_html_e( 'Choose folder: ', 'catfolders' ); ?></label>
	<div id="catf-folder-selector" class="catf-folder-selector" name="catf"></div>
	<?php // The browser uploader posts the form itself, so the chosen folder needs a real field. ?>
	<input type="hidden" name="catf" id="catf-upload-folder" value="" />
</div>
		<?php
	}

	public function postsClauses( $clauses, $query ) {
		global $wpdb;

		$postTypeValidator = apply_filters( 'catf_post_type_validator', array( 'attachment' ) );

		if ( ! in_array( $query->get( 'post_type' ), $postTypeValidator ) ) {
			return $clauses;
		}

		$catf = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$catf_GET = isset( $_GET['catf'] ) ? intval( $_GET['catf'] ) : null;

		if ( '' !== $query->get( 'catf' ) ) {
			$catf = intval( $query->get( 'catf' ) );
		}

		if ( Helpers::isListMode() ) {
			$defaultFolder   = $this->userSettings['startupFolder'];
			$defaultSortFile = $this->userSettings['sortFile'];
			if ( $defaultSortFile && '' === $query->get( 'orderby' ) ) {
				$autoOrder = Helpers::AutoOrderInListMode( $defaultSortFile );
				if ( '' !== $autoOrder ) {
					$clauses['orderby'] = $autoOrder;
				}
			}
			if ( ! \is_null( $catf_GET ) ) {
				$catf = $catf_GET;
			} else {
				$catf = $defaultFolder;
			}
		}

		if ( ! \is_null( $catf ) ) {
			if ( -1 === $catf ) {
				return $clauses;
			} elseif ( 0 === $catf ) {
				$clauses = FolderModel::getRelationsWithFolderUser( $clauses );
			} else {
				$clauses['join']  .= $wpdb->prepare( " LEFT JOIN {$wpdb->prefix}catfolders_posts AS catf_af ON catf_af.post_id = {$wpdb->posts}.ID AND catf_af.folder_id = %d ", $catf );
				$clauses['where'] .= ' AND catf_af.folder_id IS NOT NULL';
			}
		}
		return $clauses;
	}

	public function restrictManagePosts() {
		$screen = get_current_screen();

		if ( 'upload' === $screen->id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$catf    = ( ( isset( $_GET['catf'] ) ) ? intval( $_GET['catf'] ) : -1 );
			$folders = FolderModel::get_all( null, true );
			$folders = $folders['tree'];

			array_unshift(
				$folders,
				(object) array(
					'id'    => -1,
					'title' => __( 'All Folders', 'catfolders' ),
				),
				(object) array(
					'id'    => 0,
					'title' => __( 'Uncategorized', 'catfolders' ),
				)
			);

			echo '<select name="catf" id="filter-by-catf" class="catf-filter attachment-filters catf">';
			foreach ( $folders as $k => $folder ) {
				echo sprintf( '<option value="%1$d" %3$s>%2$s</option>', esc_attr( $folder->id ), esc_html( $folder->title ), selected( $folder->id, $catf, false ) );
			}
			echo '</select>';
		}
	}

	public function addAttachment( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$catf = ( ( isset( $_REQUEST['catf'] ) ) ? Helpers::sanitize_array( $_REQUEST['catf'] ) : '' );
		if ( '' !== $catf ) {
			if ( is_numeric( $catf ) ) {
				$parent = $catf;
			} else {
				$catf   = explode( '/', ltrim( rtrim( $catf, '/' ), '/' ) );
				$parent = (int) $catf[0];
				if ( $parent < 0 ) {
					$parent = 0; //important
				}
				if ( 0 === $parent && isset( $catf[1] ) && '' !== $catf[1] ) {
					// WP 7.2+ client-side uploads run in parallel, so two files from the
					// same dropped directory could both miss the folder and create it twice.
					global $wpdb;
					$lock = $wpdb->prefix . 'catf_create_folder';
					$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$parent = FolderModel::create_or_get( $catf[1], 0 );
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			FolderModel::set_attachments( $parent, array( $post_id ), false );
		}
	}

	public function deleteAttachment( $post_id ) {
		FolderModel::unset_attachment( $post_id );
	}
	public function restPrepareAttachment( $response, $post, $request ) {
		if( is_object( $response ) && isset( $response->data ) && is_array( $response->data ) ) {
			$catfolder_id = FolderModel::getFolderFromPostId( $response->data['id'] );
			$response->data['catfolder_id'] = ! is_null( $catfolder_id ) ? (int)$catfolder_id : null;
		}
		return $response;
	}
	public function attachment_fields_to_edit( $form_fields, $post ) {
		$folder_id  = (int) FolderModel::getFolderFromPostId( $post->ID );
		if( $folder_id > 0 ) {
			$folder_name = FolderModel::getFolderFromFolderId( $folder_id );
			$cat_folder  = (object) array(
				'folder_id' => $folder_id,
				'name'      => $folder_name,
			);
		} else {
			$cat_folder  = (object) array(
				'folder_id' => 0,
				'name'      => __( 'Uncategorized', 'catfolders' ),
			);
		}
		$folder_name = esc_attr( $cat_folder->name );
		$post_id     = (int) $post->ID;
		// Matches the `for` attribute WordPress generates for this field's label.
		$field_id = "attachments-{$post_id}-catf";

		if ( current_user_can( 'edit_post', $post_id ) ) {
			// A button rather than a text input: this only ever opens the folder
			// picker, and a text input does not fire click on Enter or Space, so
			// the picker was unreachable without a mouse.
			$folder_label = esc_html( $cat_folder->name );
			$control      = "<button type='button' id='{$field_id}' class='catf-attachment-edit-trigger'>{$folder_label}</button>";
		} else {
			$control = "<input id='{$field_id}' readonly type='text' value='{$folder_name}'/>";
		}

		$form_fields['catf'] = array(
			'html'  => "<div class='catf-attachment-edit-wrapper' data-folder-id='{$folder_id}' data-attachment-id='{$post_id}'>{$control}</div>",
			'label' => esc_html__( 'CatFolders location:', 'catfolders' ),
			'helps' => esc_html__( 'Click on the folder name to move this file to another folder', 'catfolders' ),
			'input' => 'html',
		);
		return $form_fields;
	}
	public function attachment_fields_to_save( $post, $attachment ) {
		if ( isset( $attachment['catf'] ) ) {
			FolderModel::set_attachments( $attachment['catf'], array( $post['ID'] ), false );
		}
		return $post;
	}
}
