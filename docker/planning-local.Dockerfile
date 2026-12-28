# Extend the preserved local image without releasing unrelated checkout changes.
FROM opts2026:pre-planning-pr-20261020
WORKDIR /var/www/html
COPY routes/planning.php routes/planning.php
COPY config/planning_local.php config/planning_local.php
COPY app/Http/Middleware/AuthenticatePlanningLocal.php app/Http/Middleware/AuthenticatePlanningLocal.php
COPY app/Http/Controllers/PlanningLocalController.php app/Http/Controllers/PlanningLocalController.php
COPY app/Services/PlanningLocalImport.php app/Services/PlanningLocalImport.php
COPY app/Console/Commands/ProvisionPlanningLocalActor.php app/Console/Commands/ProvisionPlanningLocalActor.php
COPY database/migrations/2026_10_20_180000_create_planning_local_receipts_table.php database/migrations/2026_10_20_180000_create_planning_local_receipts_table.php
RUN php -r '$p="bootstrap/app.php"; $s=file_get_contents($p); $needle="    ->withRouting("; if(substr_count($s,$needle)!==1) { exit(1); } $s=str_replace($needle,$needle."\n        api: __DIR__.".chr(39)."/../routes/planning.php".chr(39).",",$s); file_put_contents($p,$s);' \
    && php artisan route:clear && php artisan config:clear
