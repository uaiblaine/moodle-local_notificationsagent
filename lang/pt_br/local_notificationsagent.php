<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

// Project implemented by the "Recovery, Transformation and Resilience Plan.
// Funded by the European Union - Next GenerationEU\".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Brazilian Portuguese strings for local_notificationsagent.
 *
 * @package    local_notificationsagent
 * @category   string
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['Rule cancelled_help'] = 'Regra cancelada';
$string['actiondetail'] = 'Detalhe da ação';
$string['actionerror'] = 'Erro ao executar a ação ';
$string['actionid'] = 'ID da ação';
$string['actionplugins'] = 'Plugins de ação';
$string['actions'] = 'Ações';
$string['admin_breadcrumb'] = 'Administração do Agente de notificações';
$string['assign'] = 'Selecionar';
$string['assignassign'] = 'Atribuir: ';
$string['assigncancel'] = 'Cancelar';
$string['assignforced'] = 'Atribuir a regra como obrigatória';
$string['assignlocked'] = 'Outra alteração na atribuição desta regra está em andamento. Tente novamente em instantes.';
$string['assignsave'] = 'Salvar alterações';
$string['assignselectcourses'] = 'Selecionar cursos';
$string['assignselectedinfo'] = '{$a->courses} cursos e {$a->categories} categorias selecionados';
$string['assignunselectcourses'] = 'Desmarcar cursos';
$string['brokenrulebody'] = 'A regra {$a->rule} do curso {$a->course} foi pausada,';
$string['cachedef_action'] = 'Lista de ações.';
$string['cachedef_condition'] = 'Lista de condições.';
$string['cachedef_conditions'] = 'Consultas de condições em cache.';
$string['cachedef_rebuildstate'] = 'Estado da reconstrução dos gatilhos das regras por curso.';
$string['card_day'] = 'dia';
$string['card_day_plural'] = 'dias';
$string['card_hour'] = 'hora';
$string['card_hour_plural'] = 'horas';
$string['card_minute'] = 'minuto';
$string['card_minute_plural'] = 'minutos';
$string['card_second'] = 'segundo';
$string['card_second_plural'] = 'segundos';
$string['cardif'] = 'Se todas as seguintes:';
$string['cardsharedby'] = 'Compartilhada por {$a->username} no curso {$a->coursename}';
$string['cardthen'] = 'Então:';
$string['cardunless'] = 'A menos que qualquer uma das seguintes:';
$string['condition_days'] = 'Dias';
$string['condition_grade'] = 'Nota';
$string['condition_hours'] = 'Horas';
$string['condition_minutes'] = 'Minutos';
$string['condition_seconds'] = 'Segundos';
$string['conditionplugins'] = 'Plugins de condição';
$string['conditions'] = 'Condições';
$string['course_breadcrumb'] = 'Agente de notificações';
$string['courseid'] = 'ID do curso';
$string['deleteaccept'] = 'Regra excluída';
$string['deletecontent_hascontext'] = 'O item {$a->type} {$a->title} que você quer excluir está associado a outros contextos. Deseja continuar?';
$string['deletecontent_nocontext'] = 'Você vai excluir o item {$a->type} {$a->title}. Deseja continuar?';
$string['deletedowner'] = 'Usuário excluído';
$string['deletetitle'] = 'Excluir {$a->type} {$a->title}';
$string['disable_user_use'] = 'Desabilitar o uso por estudantes';
$string['disable_user_use_desc'] = 'Desabilita o uso do agente de notificações por estudantes, ou seja, por usuários que não têm a capacidade "local/notificationsagent:managecourserule".';
$string['editrule_action_error'] = 'Você deve adicionar pelo menos uma ação';
$string['editrule_activaterule'] = 'Ativar';
$string['editrule_blank'] = '…';
$string['editrule_clonerule'] = 'Adicionar regra';
$string['editrule_condition_error'] = 'Você deve adicionar pelo menos uma condição';
$string['editrule_deleterule'] = 'Excluir';
$string['editrule_editrule'] = 'Editar';
$string['editrule_execution_error'] = '{$a->timesfired} entre {$a->minimum} e {$a->maximum}';
$string['editrule_generalconditions'] = 'Condições gerais';
$string['editrule_newaction'] = 'Nova ação:';
$string['editrule_newcondition'] = 'Nova condição:';
$string['editrule_newrule'] = 'Nova regra';
$string['editrule_newtemplate'] = 'Novo modelo';
$string['editrule_orderby'] = 'Ordenar por';
$string['editrule_pauserule'] = 'Pausar';
$string['editrule_reportrule'] = 'Relatório';
$string['editrule_reports'] = 'Relatórios';
$string['editrule_required_error'] = 'Campo obrigatório';
$string['editrule_runtime'] = 'Intervalo';
$string['editrule_runtime_error'] = 'Se {$a->timesfired} for maior que 0, é preciso informar um intervalo';
$string['editrule_shareallrule'] = 'Compartilhar';
$string['editrule_sharedallrule'] = 'Compartilhada';
$string['editrule_sharerule'] = 'Compartilhar';
$string['editrule_timesfired'] = 'Nº de execuções';
$string['editrule_title'] = 'Título';
$string['editrule_type'] = 'Tipo de regra';
$string['editrule_unshareallrule'] = 'Cancelar compartilhamento';
$string['editrule_unsharerule'] = 'Cancelar compartilhamento';
$string['editrule_usetemplate'] = 'Criar a partir deste modelo';
$string['evaluaterule'] = 'Avaliar regra';
$string['evaluaterule_help'] = 'A regra é avaliada assim: ([Condição 1] **E** [Condição 2] **E** ... ) **E NÃO** ([Exceção 1] **OU** [Exceção 2] ...) -> [Ação 1]->[Ação 2]';
$string['exceptions'] = 'Exceções';
$string['export'] = 'Exportar';
$string['fullaction'] = 'Ação';
$string['fullcourse'] = 'Curso';
$string['fullrule'] = 'Regra';
$string['fulltemplate'] = 'Modelo';
$string['fulluser'] = 'Usuário';
$string['heading'] = 'Agente de notificações';
$string['hideshow'] = 'Ocultar/exibir';
$string['id'] = 'ID';
$string['import'] = 'Importar';
$string['import_apply'] = 'Importar e aplicar';
$string['import_choose'] = 'Arquivo JSON';
$string['import_desc'] = 'Selecione um arquivo JSON para importar as regras';
$string['import_error'] = 'Não foi possível importar a regra. Verifique o arquivo JSON';
$string['import_success'] = 'Regra importada com sucesso';
$string['import_title'] = 'Importar regras';
$string['import_toolarge'] = 'O arquivo é grande demais para importar (limite de 1 MB)';
$string['importrulemissingcapability'] = 'Capacidade de importar regras';
$string['invalidruleelement'] = 'A regra contém uma condição, exceção ou ação que não pode ser salva aqui.';
$string['isnotrule'] = 'O ID informado não é de uma regra.';
$string['manageactionplugins'] = 'Gerenciar plugins de ação';
$string['manageconditionplugins'] = 'Gerenciar plugins de condição';
$string['managenotificationsactionplugins'] = 'Gerenciar plugins de ação';
$string['managenotificationsconditionplugins'] = 'Gerenciar plugins de condição';
$string['max_rules_cron'] = 'Número máximo de regras por ciclo do cron';
$string['max_rules_cron_desc'] = 'Número máximo de regras por ciclo do cron';
$string['menu'] = 'Meu assistente';
$string['messageprovider:notificationsagent_message'] = 'Notificações de regras com problema';
$string['needcourseid'] = 'O ID do curso é obrigatório';
$string['no_file_selected'] = 'Nenhum arquivo selecionado';
$string['no_json_file'] = 'O arquivo não é um JSON';
$string['nosuchinstance'] = 'Nenhuma instância encontrada.';
$string['notificationaction_action'] = 'Subplugins de ação';
$string['notificationsactionpluginname'] = 'Plugin de ação';
$string['notificationsagent:assignrule'] = 'Atribuir uma regra';
$string['notificationsagent:checkrulecontext'] = 'Verificar o contexto de uma regra';
$string['notificationsagent:createrule'] = 'Criar uma regra';
$string['notificationsagent:deleterule'] = 'Excluir uma regra';
$string['notificationsagent:editrule'] = 'Editar uma regra';
$string['notificationsagent:exportrule'] = 'Exportar uma regra';
$string['notificationsagent:forcerule'] = 'Tornar uma regra obrigatória';
$string['notificationsagent:importrule'] = 'Importar uma regra';
$string['notificationsagent:manageallrule'] = 'Capacidade de gerenciar todas as regras';
$string['notificationsagent:managecourserule'] = 'Gerenciar regras no nível do curso';
$string['notificationsagent:manageownrule'] = 'Gerenciar as regras dos seus próprios cursos';
$string['notificationsagent:managesessions'] = 'Capacidade de salvar a ordem das regras';
$string['notificationsagent:managesiterule'] = 'Gerenciar regras no nível do site';
$string['notificationsagent:shareruleall'] = 'Aprovar o compartilhamento de uma regra';
$string['notificationsagent:unshareruleall'] = 'Rejeitar o compartilhamento de uma regra';
$string['notificationsagent:updateruleshare'] = 'Atualizar o estado de compartilhamento de uma regra';
$string['notificationsagent:updaterulestatus'] = 'Atualizar o status de uma regra';
$string['notificationsagent:viewassistantreport'] = 'Ver o relatório de regras';
$string['notificationsagent:viewcourserule'] = 'Capacidade de ver as regras do curso';
$string['notificationsconditionpluginname'] = 'Plugin de condição';
$string['pause_after_restore'] = 'Pausar regras após a restauração';
$string['pause_after_restore_desc'] = 'Pausa as regras após a restauração de um curso';
$string['placeholder_Course_Category_Name'] = 'Nome da categoria do curso';
$string['placeholder_Course_FullName'] = 'Nome completo do curso';
$string['placeholder_Course_Url'] = 'URL do curso';
$string['placeholder_Current_time'] = 'Hora atual';
$string['placeholder_Follow_Link'] = 'Seguir link';
$string['placeholder_Separator'] = 'Separador de mensagens';
$string['placeholder_Teacher_Address'] = 'Endereço do professor';
$string['placeholder_Teacher_Email'] = 'E-mail do professor';
$string['placeholder_Teacher_FirstName'] = 'Nome do professor';
$string['placeholder_Teacher_LastName'] = 'Sobrenome do professor';
$string['placeholder_Teacher_Username'] = 'Nome de usuário do professor';
$string['placeholder_User_Address'] = 'Endereço do usuário';
$string['placeholder_User_Email'] = 'E-mail do usuário';
$string['placeholder_User_FirstName'] = 'Nome do usuário';
$string['placeholder_User_LastName'] = 'Sobrenome do usuário';
$string['placeholder_User_Username'] = 'Nome de usuário';
$string['pluginname'] = 'Agente de notificações';
$string['privacy:metadata:actiondetail'] = 'Detalhe da ação enviada ao usuário.';
$string['privacy:metadata:actionid'] = 'Um ID de ação';
$string['privacy:metadata:courseid'] = 'Um ID de curso';
$string['privacy:metadata:createdat'] = 'Momento em que a regra foi criada.';
$string['privacy:metadata:createdby'] = 'O ID do usuário vinculado à regra.';
$string['privacy:metadata:localnotificationsagentreport'] = 'Relatório do agente de notificações.';
$string['privacy:metadata:notificationsagent_action'] = 'Armazena as ações das regras, que podem ser dirigidas a uma pessoa.';
$string['privacy:metadata:notificationsagent_action:parameters'] = 'A pessoa a quem a ação escreve, com o título e o texto da mensagem. Um nome digitado no texto de uma mensagem não pode ser encontrado por uma solicitação de dados.';
$string['privacy:metadata:notificationsagent_cache'] = 'Armazena dados em cache dos usuários.';
$string['privacy:metadata:notificationsagent_cache:cache'] = 'Os dados em cache.';
$string['privacy:metadata:notificationsagent_cache:startdate'] = 'A data de início do cache.';
$string['privacy:metadata:notificationsagent_cache:userid'] = 'O ID do usuário associado ao cache.';
$string['privacy:metadata:notificationsagent_launched'] = 'Armazena informações sobre as notificações disparadas para os usuários.';
$string['privacy:metadata:notificationsagent_launched:timecreated'] = 'O momento em que o registro foi criado.';
$string['privacy:metadata:notificationsagent_launched:timemodified'] = 'O momento em que o registro foi modificado pela última vez.';
$string['privacy:metadata:notificationsagent_launched:timesfired'] = 'Número de vezes que a regra foi disparada.';
$string['privacy:metadata:notificationsagent_launched:userid'] = 'O ID do usuário relacionado à regra disparada.';
$string['privacy:metadata:notificationsagent_rule'] = 'Armazena as regras criadas pelos usuários.';
$string['privacy:metadata:notificationsagent_rule:createdat'] = 'O momento em que a regra foi criada.';
$string['privacy:metadata:notificationsagent_rule:createdby'] = 'O ID do usuário que criou a regra.';
$string['privacy:metadata:notificationsagent_triggers'] = 'Armazena os gatilhos associados aos usuários.';
$string['privacy:metadata:notificationsagent_triggers:ruleoff'] = 'A regra associada ao gatilho.';
$string['privacy:metadata:notificationsagent_triggers:startdate'] = 'A data de início do gatilho.';
$string['privacy:metadata:notificationsagent_triggers:userid'] = 'O ID do usuário associado ao gatilho.';
$string['privacy:metadata:notificationsagentreport'] = 'Registra as mensagens enviadas aos usuários, que podem conter dados de usuário.';
$string['privacy:metadata:notificationsagentrule'] = 'Armazena regras que contêm dados de usuário.';
$string['privacy:metadata:ruleid'] = 'Um ID de regra';
$string['privacy:metadata:timestamp'] = 'Data e hora da ação enviada.';
$string['privacy:metadata:userid'] = 'O ID do usuário vinculado a esta tabela.';
$string['report'] = 'Relatório do agente de notificações';
$string['rulecancelled'] = 'Regra cancelada';
$string['ruledownload'] = 'Exportar regra como';
$string['ruleid'] = 'ID da regra';
$string['rulename'] = 'Nome da regra';
$string['rulesaved'] = 'Regra salva';
$string['rulesaved_rebuildqueued'] = 'Regra salva. O agendamento das notificações será concluído em segundo plano.';
$string['settings'] = 'Configurações';
$string['shareaccept'] = 'Regra compartilhada';
$string['shareallcontent'] = 'Você vai aprovar a regra compartilhada {$a->title}. Deseja continuar?';
$string['sharealltitle'] = 'Aprovar a regra compartilhada {$a->title}';
$string['sharecontent'] = 'Você vai compartilhar a regra {$a->title} com o administrador. Deseja continuar?';
$string['sharereject'] = 'Regra rejeitada';
$string['sharetitle'] = 'Compartilhar a regra {$a->title}';
$string['startdate'] = 'Configuração das datas das atividades';
$string['startdate_desc'] = 'Use uma linha para cada atividade, com o padrão: pluginname|tablename|startdate|startend';
$string['status_acceptactivated'] = 'Regra ativada';
$string['status_acceptpaused'] = 'Regra pausada';
$string['status_activatecontent'] = 'Você vai ativar a regra {$a->title}. Deseja continuar?';
$string['status_activatetitle'] = 'Ativar a regra {$a->title}';
$string['status_active'] = 'Ativa';
$string['status_broken'] = 'Com problema';
$string['status_pausecontent'] = 'Você vai pausar a regra {$a->title}. Deseja continuar?';
$string['status_paused'] = 'Pausada';
$string['status_pausetitle'] = 'Pausar a regra {$a->title}';
$string['status_required'] = 'Obrigatória';
$string['statusactivate'] = 'Ativar';
$string['statuspause'] = 'Pausar';
$string['subplugintype_notificationsaction'] = 'Plugin de ação';
$string['subplugintype_notificationsaction_plural'] = 'Plugins de ação';
$string['subplugintype_notificationsagentaction'] = 'Subplugins de ação';
$string['subplugintype_notificationscondition'] = 'Plugin de condição';
$string['subplugintype_notificationscondition_plural'] = 'Plugins de condição';
$string['tasknotifybrokenrule'] = 'Avisar o dono de uma regra de notificação que ela foi pausada';
$string['taskrebuildtriggers'] = 'Reconstruir os gatilhos das regras de notificação';
$string['taskschedulerules'] = 'Agendar as regras de notificação que passaram a valer em um curso';
$string['tasktriggers'] = 'Tarefa de gatilhos de notificações';
$string['timestamp'] = 'Data';
$string['tracelog'] = 'Log de rastreamento';
$string['tracelog_desc'] = 'Log de rastreamento. Desabilite em um site de produção';
$string['type_rule'] = 'regra';
$string['type_sharedrule'] = 'regra compartilhada';
$string['type_template'] = 'modelo';
$string['unshareaccept'] = 'Compartilhamento da regra cancelado';
$string['unshareallcontent'] = 'Você vai rejeitar a regra compartilhada {$a->title}. Deseja continuar?';
$string['unsharealltitle'] = 'Rejeitar a regra compartilhada {$a->title}';
$string['unsharecontent'] = 'Você vai deixar de compartilhar a regra {$a->title} com o administrador. Deseja continuar?';
$string['unsharetitle'] = 'Cancelar o compartilhamento da regra {$a->title}';
$string['userid'] = 'ID do usuário';
