<?php
namespace Drupal\thinkrium_importer\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\Entity\NodeType;
use Drupal\node\Entity\Node;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\file\Entity\File;
use Drupal\thinkrium_importer\Service\Reader;
use Drupal\thinkrium_importer\Service\Detector;
use Drupal\thinkrium_importer\Service\ViewGenerator;

final class ImportForm extends FormBase {
  private static function authorized(bool $publish = FALSE): bool {
    $account = \Drupal::currentUser();
    foreach (['administer spreadsheet imports', 'administer content types', 'administer node fields', 'administer node form display', 'administer node display', 'bypass node access'] as $permission) {
      if (!$account->hasPermission($permission)) { return FALSE; }
    }
    return !$publish || $account->hasPermission('publish spreadsheet imports');
  }
  public function getFormId(): string { return 'thinkrium_importer_form'; }
  public function buildForm(array $form, FormStateInterface $form_state): array {
    if (!self::authorized()) { throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(); }
    $rows = $form_state->get('rows');
    if (!$rows) {
      $form['upload'] = ['#type'=>'managed_file','#title'=>$this->t('Spreadsheet'),'#required'=>TRUE,'#upload_location'=>'temporary://thinkrium_importer/','#upload_validators'=>['FileExtension'=>['extensions'=>'csv xlsx'],'FileSizeLimit'=>['fileLimit'=>5242880]]];
      $form['headers'] = ['#type'=>'checkbox','#title'=>$this->t('First row contains field names'),'#default_value'=>TRUE];
      $form['actions']['#type'] = 'actions';
      $form['actions']['submit'] = ['#type'=>'submit','#value'=>$this->t('Analyze spreadsheet')];
      return $form;
    }
    $form['intro'] = ['#markup'=>$this->t('@count data rows. Review field names and types before importing. Dates must be ISO format; date-times are interpreted as UTC.', ['@count'=>count($rows)])];
    $form['bundle_label'] = ['#type'=>'textfield','#title'=>$this->t('New content type name'),'#required'=>TRUE,'#maxlength'=>64];
    $form['bundle'] = ['#type'=>'machine_name','#title'=>$this->t('Content type machine name'),'#machine_name'=>['exists'=>[NodeType::class,'load'],'source'=>['bundle_label']],'#maxlength'=>32,'#required'=>TRUE];
    $form['columns'] = ['#type'=>'table','#header'=>[$this->t('Column'),$this->t('Field name'),$this->t('Field type'),$this->t('Example')],'#tree'=>TRUE];
    foreach ($form_state->get('labels') as $i=>$label) {
      $values = array_map(static fn($r)=>$r[$i] ?? '', $rows);
      $examples = array_values(array_filter($values, static fn($v)=>trim($v)!==''));
      $form['columns'][$i]['index'] = ['#plain_text'=>(string)($i+1)];
      $form['columns'][$i]['label'] = ['#type'=>'textfield','#default_value'=>$label,'#required'=>TRUE,'#maxlength'=>128];
      $form['columns'][$i]['type'] = ['#type'=>'select','#options'=>Detector::TYPES + ['skip'=>'Skip column'],'#default_value'=>Detector::detect($values,$label)];
      $form['columns'][$i]['example'] = ['#plain_text'=>mb_substr($examples[0] ?? '',0,100)];
    }
    $options = ['generated'=>'Generate row titles']; foreach ($form_state->get('labels') as $i=>$label) { $options['c'.$i]=$label; }
    $form['title_column'] = ['#type'=>'select','#title'=>$this->t('Node title source'),'#options'=>$options];
    $form['publish'] = ['#type'=>'checkbox','#title'=>$this->t('Publish imported content'),'#default_value'=>FALSE,'#access'=>self::authorized(TRUE)];
    $form['actions']['#type']='actions';
    $form['actions']['submit']=['#type'=>'submit','#value'=>$this->t('Validate and import')];
    $form['actions']['restart']=['#type'=>'link','#title'=>$this->t('Start over'),'#url'=>\Drupal\Core\Url::fromRoute('thinkrium_importer.import')];
    return $form;
  }
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!self::authorized((bool)$form_state->getValue('publish'))) { $form_state->setErrorByName('upload',$this->t('Access denied.')); return; }
    if (!$form_state->get('rows')) {
      try {
        $file = File::load((int)($form_state->getValue('upload')[0] ?? 0));
        if (!$file || !$file->isTemporary() || (int)$file->getOwnerId() !== (int)$this->currentUser()->id() || !$file->access('view') || !preg_match('~^temporary://thinkrium_importer/[^/]+$~D', $file->getFileUri())) { throw new \RuntimeException('Upload a spreadsheet.'); }

 $rows = Reader::read(
  $file->getFileUri(),
  strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION))
);


          if (!$rows) { throw new \RuntimeException('Spreadsheet is empty.'); }
        $width = max(array_map('count',$rows));
        $header = $form_state->getValue('headers') ? array_shift($rows) : [];
        if (!$rows || count($rows)>2000) { throw new \RuntimeException('Provide 1 to 2,000 data rows.'); }
        $labels=[]; for ($i=0;$i<$width;$i++) { $labels[]=mb_substr(trim($header[$i] ?? '') ?: 'Column '.($i+1),0,128); }
        $form_state->set('pending_rows',$rows)->set('pending_labels',$labels);
      } catch (\Throwable $e) { 
          \Drupal::logger('thinkrium_importer')->error(
            'Spreadsheet rejected for user @uid: @error in @file on line @line',
            [
              '@uid' => $this->currentUser()->id(),
              '@error' => $e->getMessage(),
              '@file' => $e->getFile(),
              '@line' => $e->getLine(),
            ]
          );
          $form_state->setErrorByName('upload',$this->t('Cannot read spreadsheet. Check format, encoding and size limits.')); }
      return;
    }
    $bundle=$form_state->getValue('bundle');
    if (NodeType::load($bundle)) { $form_state->setErrorByName('bundle',$this->t('Content type already exists.')); }
    $fields=[]; $used=[];
    foreach ($form_state->getValue('columns') as $i=>$column) {
      $type=$column['type']; if ($type==='skip') { continue; } if (!isset(Detector::TYPES[$type]) || !isset($form_state->get('labels')[$i])) { $form_state->setErrorByName('columns',$this->t('Invalid column configuration.')); continue; }
      $slug=strtolower(\Drupal::transliteration()->transliterate($column['label'],'en','_'));
      $slug=trim(preg_replace('/[^a-z0-9]+/','_',$slug),'_') ?: 'column_'.($i+1);
      $base='field_'.substr($slug,0,20); $name=$base; $n=1;
      while (isset($used[$name]) || FieldStorageConfig::loadByName('node',$name)) { if (++$n > 1000) { $form_state->setErrorByName('columns',$this->t('Too many conflicting field names.')); break; } $name=$base.'_'.$n; }
      $used[$name]=TRUE; $fields[$i]=['name'=>$name,'label'=>$column['label'],'type'=>$type];
    }
    if (!$fields) { $form_state->setErrorByName('columns',$this->t('Select at least one field.')); }
    $converted=[]; $titleSource=$form_state->getValue('title_column');
    foreach ($form_state->get('rows') as $r=>$row) {
      $record=[];
      foreach ($fields as $i=>$field) {
        try { $v=Detector::convert($row[$i] ?? '',$field['type']); if ($v!==NULL) { $record[$field['name']]=$v; } }
        catch (\InvalidArgumentException $e) { $form_state->setErrorByName('columns]['.$i.'][type',$this->t('Data row @row, column @column: @error',['@row'=>$r+1,'@column'=>$i+1,'@error'=>$e->getMessage()])); }
      }
      $title=$titleSource==='generated' ? '' : trim($row[(int)substr($titleSource,1)] ?? '');
      $record['title']=mb_substr($title ?: $form_state->getValue('bundle_label').' '.($r+1),0,255);
      $converted[]=$record;
    }
    $form_state->set('fields',$fields)->set('converted',$converted);
  }
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$form_state->get('rows')) { $form_state->set('rows',$form_state->get('pending_rows'))->set('labels',$form_state->get('pending_labels'))->set('pending_rows',NULL)->set('pending_labels',NULL); $form_state->setRebuild(); return; }
    if (!self::authorized((bool)$form_state->getValue('publish'))) { throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(); }
    $bundle=$form_state->getValue('bundle');
    $lock=\Drupal::lock();
    if (!$lock->acquire('thinkrium_importer.schema', 120)) { $this->messenger()->addError($this->t('Another schema import is running. Try again.')); $form_state->setRebuild(); return; }
    $transaction=\Drupal::database()->startTransaction();
    try {
      if (NodeType::load($bundle)) { throw new \RuntimeException('Bundle exists.'); }
      NodeType::create(['type'=>$bundle,'name'=>$form_state->getValue('bundle_label')])->save();
      $fields = $form_state->get('fields');
      foreach ($fields as $field) {
        $type = $field['type'];
        $settings = [];
        if ($type === 'decimal') {
          $settings = ['precision' => 20, 'scale' => 6];
        }
        if (in_array($type, ['date', 'datetime'], TRUE)) {
          $settings = ['datetime_type' => $type === 'date' ? 'date' : 'datetime'];
          $type = 'datetime';
        }
        FieldStorageConfig::create(['field_name' => $field['name'], 'entity_type' => 'node', 'type' => $type, 'settings' => $settings, 'cardinality' => 1])->save();
        FieldConfig::create(['field_name' => $field['name'], 'entity_type' => 'node', 'bundle' => $bundle, 'label' => $field['label']])->save();
      }

      // Load displays only after all field definitions exist.
      $fieldManager = \Drupal::service('entity_field.manager');
      $fieldManager->clearCachedFieldDefinitions();
      $definitions = $fieldManager->getFieldDefinitions('node', $bundle);
      $repo = \Drupal::service('entity_display.repository');
      $formDisplay = $repo->getFormDisplay('node', $bundle);
      $viewDisplay = $repo->getViewDisplay('node', $bundle);
      $plugins = [
        'string' => ['string_textfield', 'string'],
        'string_long' => ['string_textarea', 'basic_string'],
        'integer' => ['number', 'number_integer'],
        'decimal' => ['number', 'number_decimal'],
        'boolean' => ['boolean_checkbox', 'boolean'],
        'datetime' => ['datetime_default', 'datetime_default'],
        'email' => ['email_default', 'basic_string'],
      ];
      $weight = 10;
      foreach ($fields as $field) {
        $name = $field['name'];
        if (!isset($definitions[$name], $plugins[$definitions[$name]->getType()])) {
          throw new \RuntimeException('Missing field definition or display mapping.');
        }
        [$widget, $formatter] = $plugins[$definitions[$name]->getType()];
        $formDisplay->setComponent($name, ['type' => $widget, 'weight' => $weight, 'region' => 'content']);
        $viewDisplay->setComponent($name, ['type' => $formatter, 'label' => 'above', 'weight' => $weight, 'region' => 'content']);
        $weight++;
      }
      $formDisplay->save();
      $viewDisplay->save(); unset($transaction);
    } catch (\Throwable $e) { $transaction->rollBack(); \Drupal::logger('thinkrium_importer')->error('Schema creation failed for bundle @bundle.', ['@bundle'=>$bundle]); $this->messenger()->addError($this->t('Schema creation failed. Inspect content types before retrying.')); $form_state->setRebuild(); return; } finally { $lock->release('thinkrium_importer.schema'); }
    \Drupal::logger('thinkrium_importer')->notice('Import started for bundle @bundle by user @uid.', ['@bundle'=>$bundle,'@uid'=>$this->currentUser()->id()]);
    $operations=[];
    foreach (array_chunk($form_state->get('converted'),25) as $chunk) { $operations[]=[[self::class,'importChunk'],[$bundle,$chunk,(bool)$form_state->getValue('publish'),(int)$this->currentUser()->id()]]; }
    $operations[] = [[self::class, 'createImportedView'], [$bundle, $form_state->getValue('bundle_label'), $fields, (int) $this->currentUser()->id()]];
    batch_set(['title'=>$this->t('Importing spreadsheet'),'operations'=>$operations,'finished'=>[self::class,'finished']]);
    $form_state->setRedirect('system.admin_content');
  }
  public static function importChunk(string $bundle,array $rows,bool $publish,int $uid,array &$context): void {
    if ((int)\Drupal::currentUser()->id() !== $uid || !self::authorized($publish) || !NodeType::load($bundle)) { throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(); }
    foreach ($rows as $row) {
      try {
        $node=Node::create($row+['type'=>$bundle,'status'=>$publish?1:0,'uid'=>$uid]);
        $violations=$node->validate(); if (count($violations)) { throw new \RuntimeException((string)$violations); }
        if (!$node->access('create')) { throw new \RuntimeException('Create denied.'); }
        $node->save(); $context['results']['created']=($context['results']['created']??0)+1;
      } catch (\Throwable $e) { $context['results']['failed']=($context['results']['failed']??0)+1; if (count($context['results']['errors']??[])<10) { $context['results']['errors'][]='A record failed validation or could not be saved.'; } }
    }
  }
  public static function createImportedView(string $bundle, string $label, array $fields, int $uid, array &$context): void {
    if ((int) \Drupal::currentUser()->id() !== $uid || !self::authorized() || !NodeType::load($bundle)) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    try {
      $view = ViewGenerator::create($bundle, $label, $fields);
      $storage = \Drupal::entityTypeManager()->getStorage('view');
      $storage->resetCache([$view->id()]);
      if (!$storage->load($view->id())) {
        throw new \RuntimeException('Saved View could not be loaded.');
      }
      \Drupal::service('router.builder')->setRebuildNeeded();
      $context['results']['view_path'] = 'workbooks/' . $bundle;
      $context['results']['view_id'] = $view->id();
      try {
        $chart = ViewGenerator::createChart($view, $bundle, $label, $fields);
        if ($chart) {
          $storage->resetCache([$chart->id()]);
          if (!$storage->load($chart->id())) {
            throw new \RuntimeException('Saved chart View could not be loaded.');
          }
          $context['results']['chart_path'] = 'workbooks/' . $bundle . '/chart';
          \Drupal::service('router.builder')->setRebuildNeeded();
        } else {
          $context['results']['chart_skipped'] = TRUE;
        }
      } catch (\Throwable $e) {
        \Drupal::logger('thinkrium_importer')->error('Chart creation failed for @bundle: @error', ['@bundle' => $bundle, '@error' => $e->getMessage()]);
        $context['results']['chart_error'] = $e->getMessage();
      }

    } catch (\Throwable $e) {
      \Drupal::logger('thinkrium_importer')->error('View creation failed for @bundle: @error', ['@bundle' => $bundle, '@error' => $e->getMessage()]);
      $context['results']['view_error'] = $e->getMessage();
    }
  }
  public static function finished(bool $success,array $results,array $operations): void {
    \Drupal::logger('thinkrium_importer')->notice('Import finished: @created created, @failed failed.', ['@created'=>$results['created']??0,'@failed'=>$results['failed']??0]);
    $m=\Drupal::messenger(); $m->addStatus(t('Created @created records; @failed failed.',['@created'=>$results['created']??0,'@failed'=>$results['failed']??0]));
    if (!empty($results['view_path'])) {
      $m->addStatus(t('Created View @id. <a href=":link">Open imported spreadsheet</a>', ['@id' => $results['view_id'], ':link' => '/' . $results['view_path']]));
    } elseif (isset($results['view_error'])) {
      $m->addError(t('Records were imported, but View creation failed: @error', ['@error' => $results['view_error']]));
    }
    if (!empty($results['chart_path'])) {
      $m->addStatus(t('Created chart View. <a href=":link">Open chart</a>', [':link' => '/' . $results['chart_path']]));
    } elseif (isset($results['chart_error'])) {
      $m->addError(t('Chart creation failed: @error', ['@error' => $results['chart_error']]));
    } elseif (!empty($results['chart_skipped'])) {
      $m->addWarning(t('Chart skipped: no integer or decimal columns were imported.'));
    }
    if (!$success) { $m->addError(t('Batch interrupted. Some records may already exist.')); }
    foreach ($results['errors']??[] as $error) { $m->addError(t('@error',['@error'=>$error])); }
  }
}
