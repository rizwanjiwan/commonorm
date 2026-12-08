<?xml version="1.0" encoding="UTF-8"?>
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="NAMESPACE\entities\ComparisonRecord" table="comparison_records" repository-class="NAMESPACE\repositories\ComparisonRecordRepository">
    <id name="id" column="id" type="bigint"/>
    <field name="name" column="name" type="string" length="80" nullable="false"/>
  </entity>
</doctrine-mapping>
