<?xml version="1.0" encoding="UTF-8"?>
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="NAMESPACE\entities\AuditRecord" table="audit_records" repository-class="NAMESPACE\repositories\AuditRecordRepository">
    <id name="id" column="id" type="integer">
      <options><option name="commonormGenerated">true</option></options>
    </id>
    <id name="fileId" column="file_id" type="integer"/>
    <field name="details" column="details" type="string" length="120" nullable="false"/>
    <field name="created" column="created" type="commonorm_timestamp" nullable="false"/>
  </entity>
</doctrine-mapping>
