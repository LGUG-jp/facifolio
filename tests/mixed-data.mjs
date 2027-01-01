import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

// editFixture が作成した一時領域だけを使い、接続先を引数や環境変数から受け取らない。
export async function mixedFixture(users, quick) {
  const app = await editFixture(users, 300)
  try {
    const fields = quick ? 1 : 20
    const history = quick ? 100 : 10000
    const equipment = quick ? 300 : 3000
    app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
      BEGIN;
      INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
      UPDATE park_csv_grants SET allowed=1 WHERE user_id=3;
      INSERT INTO master_items(domain,template_key,category,name) VALUES
        ('park','park.etype.bench','equipment_type','ベンチ'),
        ('park','park.itype.daily','inspection_type','日常点検');
      INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('点検員甲','internal',1,1);
      WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<${equipment})
        INSERT INTO equipments(id,facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
        SELECT i,(i-1)/10+1,'設備'||i,1,1,'new',1,'2025-01-01' FROM n;
      WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<${history})
        INSERT INTO inspection_batches(id,created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
        SELECT i,1,1,(i-1)%${equipment}/10+1,'架空'||i,'fixture','2025-04-01' FROM n;
      INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspected_on,inspector_person_id,
        inspector_name,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
        SELECT id,facility_id,(id-1)%${equipment}+1,2,'2025-04-01',1,'点検員甲','normal','','','日常点検','unknown',1,created_at
        FROM inspection_batches;
      WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<${fields})
        INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type)
        SELECT i,'load.'||i,'facility','項目'||i,'text' FROM n;
      INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw)
        SELECT d.id,f.id,'entered','値'||f.id FROM custom_field_definitions d CROSS JOIN facilities f;
      INSERT INTO attachments(id,facility_id,attachment_kind,created_by,created_at)
        SELECT id,id,'drawing',1,'2025-01-01' FROM facilities;
      INSERT INTO attachment_versions(attachment_id,revision,storage_key,original_filename,mime_type,size_bytes,
        sha256,created_by,created_at)
        SELECT id,1,printf('%032x',id),'図面.pdf','application/pdf',1,printf('%064x',id),1,created_at FROM attachments;
      COMMIT;`)
    const counts = JSON.parse(app.sql(`SELECT json_object(
      'parks',(SELECT count(*) FROM facilities),'equipment',(SELECT count(*) FROM equipments),
      'history',(SELECT count(*) FROM inspections),'values',(SELECT count(*) FROM custom_field_values),
      'attachments',(SELECT count(*) FROM attachments),'sessions',(SELECT count(DISTINCT user_id) FROM auth_sessions))`))
    assert.deepEqual(counts, { parks: 300, equipment, history, values: fields * 300, attachments: 300, sessions: users })
    for (const actor of app.actors) {
      actor.csrf = hidden((await actor.request('edit&department_id=1&id=1')).body, 'csrf')
    }
    return { ...app, counts, fields }
  } catch (error) {
    await app.dispose()
    throw error
  }
}
