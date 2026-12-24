Administração
=============

Gerenciando os tipos de condição
--------------------------------

*Administração do site > Plugins > Inscrições > Enrolment conditions > Manage conditions* lista os tipos de condição instalados, com a versão, a chave *Enabled* (habilitado), o link para as configurações (quando houver) e *Uninstall* (desinstalar).

.. figure:: ../img/admin-manageconditions.png
   :alt: Página Manage conditions com os sete tipos de condição habilitados.
   :width: 100%

   Os tipos de condição instalados.

Um tipo desabilitado deixa de ser oferecido aos professores. Os métodos de inscrição que já o usam mantêm a condição na árvore, mas ela não pode mais ser avaliada: o resultado é *desconhecido*. O ``enrol_conditional`` então recusa novas autoinscrições, e as reavaliações nunca suspendem, removem ou reativam ninguém por causa dela.

Listas de consulta
------------------

A condição *List from a query* só oferece as listas que um administrador definiu nas configurações dela (*Manage conditions* e depois *Settings* de *List from a query*):

Number of lists
   Quantas listas podem ser definidas (padrão 3, no máximo 20).

Keep results for
   Por quanto tempo os usernames devolvidos por uma consulta são reaproveitados antes de ela rodar de novo (padrão 5 minutos; 0 roda a cada avaliação, exceto que uma reavaliação agendada reaproveita um resultado por até 5 segundos).

Maximum usernames in a list
   A maior lista que uma consulta pode devolver (padrão 500.000). Uma lista maior não é lida, a condição dela fica desconhecida, e a consulta é recusada ao salvar as configurações.

Name e Query
   Para cada lista. O nome aparece para os professores e para os usuários que não cumprem a condição; nome vazio desabilita a lista. A consulta é um único ``SELECT`` (ou ``WITH ... SELECT``) que devolve uma coluna chamada ``username``. Use ``{tabela}`` nos nomes de tabela; ``:courseid`` é o curso do método de inscrição.

.. figure:: ../img/admin-querylists.png
   :alt: Configurações de List from a query com duas listas definidas.
   :width: 100%

   Duas listas definidas pelo administrador.

Ao salvar as configurações, cada consulta é verificada e executada uma vez. São recusadas consultas com ``;``, comentários, comandos que alteram dados, ``INTO`` ou funções de espera e de leitura de arquivos do servidor.

.. warning::
   As consultas rodam com as permissões de banco do Moodle e podem ler qualquer tabela, inclusive senhas e dados pessoais. As verificações pegam erros comuns, não um administrador mal-intencionado. Revise cada consulta como se fosse código.

Exemplo, os usuários de uma instituição:

.. code-block:: text

   SELECT username FROM {user} WHERE institution = 'IFRN' AND deleted = 0

Reavaliações
------------

Os métodos de inscrição que usam este motor (o ``enrol_conditional`` e qualquer outro que implemente ``\local_enrolconditions\enforceable``) escolhem, por instância, quando as inscrições existentes são reavaliadas e o que acontece quando as condições deixam de ser cumpridas. Em *Administração do site > Plugins > Inscrições > Enrolment conditions > Re-checks* fica a configuração comum a todos:

Enrolments per periodic check
   Máximo de inscrições reavaliadas a cada execução da tarefa agendada (padrão 500). A execução seguinte continua de onde a anterior parou.

Tarefas agendadas
-----------------

*Re-check the conditions of existing enrolments* roda de hora em hora e reavalia, em lotes, as inscrições das instâncias com a reavaliação periódica.

As reavaliações por evento rodam em segundo plano, numa tarefa ad hoc que o cron executa logo depois do evento. Quando há uma restauração em andamento num curso que uma condição cita, a tarefa reavalia o usuário mais tarde, até a restauração terminar.

*Delete files of usernames no longer used by any condition* (``enrolcond_userfile``) roda diariamente e apaga, depois de um dia, os arquivos que nenhuma condição usa mais.
