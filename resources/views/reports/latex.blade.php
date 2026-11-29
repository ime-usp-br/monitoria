\documentclass[12pt, portuguese, a4paper, pdftex, fleqn]{article}
\usepackage{adjustbox}
\usepackage[portuguese]{babel}
\usepackage[scaled=.92]{helvet}
\usepackage{fancyhdr}
\usepackage{float}
\usepackage{indentfirst}
\usepackage[hidelinks]{hyperref}
\usepackage[svgnames,table]{xcolor}
\usepackage{booktabs, makecell, longtable}
\usepackage[a4paper,inner=1.5cm,outer=1.5cm,top=1cm,bottom=1cm,bindingoffset=0cm]{geometry}
\usepackage{blindtext}
\usepackage{pdflscape}
\geometry{textwidth=\paperwidth, textheight=\paperheight, noheadfoot, nomarginpar}

\renewcommand{\familydefault}{\sfdefault}

\pagestyle{fancy}
\fancyhead{}
\renewcommand{\headrulewidth}{0pt}

\begin{document}
\begin{titlepage}
\begin{center}
\begin{minipage}{0.3\textwidth}
\begin{figure}[H]
 \includegraphics[scale=0.2]{{!! 'images/logo_ime.jpg' !!}}
\end{figure}
\end{minipage} \hfill
\begin{minipage}{0.2\textwidth}
\begin{figure}[H]
 \includegraphics[scale=0.55]{{!! 'images/logo_usp.jpg' !!}}
\end{figure}
\end{minipage}\\[8cm]

{\Large \textbf{Resumo do processo de seleção dos monitores das disciplinas de graduação do IME no {!! \App\Services\LatexEscaper::escape($data->period) !!} de {!! $data->year !!}}}\\[5cm]

\hspace{.45\textwidth}
\vfill
\vspace{1cm}
\large \textbf{São Paulo}
\large \textbf{{!! now()->year !!}}
\end{center}
\thispagestyle{empty}
\pagebreak
\end{titlepage}

\section*{Visão Global}

No {!! \App\Services\LatexEscaper::escape($data->period) !!} de {!! $data->year !!} foram cadastradas no Sistema Jupiter
{!! $data->totals['classes'] !!} turmas, sendo
{!! $data->department('MAC', 'classes') !!} do Departamento de Ciência da Computação,
{!! $data->department('MAP', 'classes') !!} do Departamento de Matemática Aplicada,
{!! $data->department('MAE', 'classes') !!} do Departamento de Estatística e
{!! $data->department('MAT', 'classes') !!} do Departamento de Matemática.

No mesmo semestre foram solicitados {!! $data->totals['requested'] !!} monitores pelos docentes, sendo
{!! $data->department('MAC', 'requested') !!} do Departamento de Ciência da Computação,
{!! $data->department('MAP', 'requested') !!} do Departamento de Matemática Aplicada,
{!! $data->department('MAE', 'requested') !!} do Departamento de Estatística e
{!! $data->department('MAT', 'requested') !!} do Departamento de Matemática.

Foram feitas {!! $data->totals['enrollments'] !!} inscrições nas vagas de monitoria por parte de
{!! $data->totals['students'] !!} alunos, sendo
{!! $data->department('MAC', 'enrollments') !!} do Departamento de Ciência da Computação,
{!! $data->department('MAP', 'enrollments') !!} do Departamento de Matemática Aplicada,
{!! $data->department('MAE', 'enrollments') !!} do Departamento de Estatística e
{!! $data->department('MAT', 'enrollments') !!} do Departamento de Matemática.

Foram selecionados {!! $data->totals['selections'] !!} monitores no total, sendo
{!! $data->department('MAC', 'selections') !!} do Departamento de Ciência da Computação,
{!! $data->department('MAP', 'selections') !!} do Departamento de Matemática Aplicada,
{!! $data->department('MAE', 'selections') !!} do Departamento de Estatística e
{!! $data->department('MAT', 'selections') !!} do Departamento de Matemática.

\begin{table}[h]
    \caption{Resumo dos dados gerais.}
    \begin{center}
        \begin{tabular}{ l c c c c c }
            \hline
            & Total & MAC & MAP & MAE & MAT\\
            \hline
            Turmas & {!! $data->totals['classes'] !!} & {!! $data->department('MAC', 'classes') !!} & {!! $data->department('MAP', 'classes') !!} & {!! $data->department('MAE', 'classes') !!} & {!! $data->department('MAT', 'classes') !!} \\
            Vagas solicitadas & {!! $data->totals['requested'] !!} & {!! $data->department('MAC', 'requested') !!} & {!! $data->department('MAP', 'requested') !!} & {!! $data->department('MAE', 'requested') !!} & {!! $data->department('MAT', 'requested') !!} \\
            Inscrições & {!! $data->totals['enrollments'] !!} & {!! $data->department('MAC', 'enrollments') !!} & {!! $data->department('MAP', 'enrollments') !!} & {!! $data->department('MAE', 'enrollments') !!} & {!! $data->department('MAT', 'enrollments') !!} \\
            Monitores eleitos & {!! $data->totals['selections'] !!} & {!! $data->department('MAC', 'selections') !!} & {!! $data->department('MAP', 'selections') !!} & {!! $data->department('MAE', 'selections') !!} & {!! $data->department('MAT', 'selections') !!} \\
            \hline
        \end{tabular}
    \end{center}
\end{table}

{!! \App\Services\LatexEscaper::escape($data->tutorSummary['label']) !!}

@if($data->graphs['pie'])
\begin{figure}[H]
\includegraphics[scale=0.6]{{!! $data->graphs['pie'] !!}}
\end{figure}
@endif

@if($data->graphs['departments'])
A figura abaixo mostra a relação de monitorias dos departamentos ao longo do tempo.
\begin{figure}[H]
\includegraphics[scale=0.6]{{!! $data->graphs['departments'] !!}}
\end{figure}
@endif

\pagebreak

@if(array_sum(array_map(fn ($rows) => count($rows), $data->internalTables)) > 0)
\begin{landscape}
\section*{Detalhamento por Departamento}

@foreach($data->departmentAbbreviations() as $abbr)
@php($rows = $data->internalTables[$abbr] ?? [])
@if(count($rows) > 0)
\subsection*{Departamento de {!! \App\Services\LatexEscaper::escape($data->department($abbr, 'name')) !!}}

\begin{footnotesize}
\begin{longtable}{c  c  p{4cm}  p{4cm} p{4cm} p{8cm}}
    \caption{Relação de monitores eleitos do Departamento de {!! \App\Services\LatexEscaper::escape($data->department($abbr, 'name')) !!}.}\\
    \toprule
    \makecell[b]{Sigla\\ da \\Disciplina} & \makecell[b]{Código \\da \\Turma} & \makecell[b]{Nome da Disciplina} & \makecell[b]{Professor(a) Solicitante} & \makecell[b]{Monitores Eleitos} & \makecell[b]{Curso} \\
    \midrule
\endfirsthead
    \caption[]{Relação de monitores eleitos do Departamento de {!! \App\Services\LatexEscaper::escape($data->department($abbr, 'name')) !!} (cont.).} \\
    \toprule
    \makecell[b]{Sigla\\ da \\Disciplina} & \makecell[b]{Código\\ da \\Turma} & \makecell[b]{Nome da Disciplina} & \makecell[b]{Professor(a) Solicitante} & \makecell[b]{Monitores Eleitos} & \makecell[b]{Curso} \\
    \midrule
\endhead
    \multicolumn{5}{r}{\footnotesize\itshape Continua na próxima página}
\endfoot
\endlastfoot
@foreach($rows as $row)
    {!! \App\Services\LatexEscaper::escape($row['coddis']) !!} &
    {!! \App\Services\LatexEscaper::escape($row['codtur']) !!} &
    {!! \App\Services\LatexEscaper::escape($row['nomdis']) !!} &
    \href{mailto:{!! \App\Services\LatexEscaper::escape($row['instructor_email']) !!}}{{!! \App\Services\LatexEscaper::escape($row['instructor']) !!}} &
    \makecell[l]{@foreach($row['selections'] as $selection) \href{mailto:{!! \App\Services\LatexEscaper::escape($selection['email']) !!}}{{!! \App\Services\LatexEscaper::escape($selection['name']) !!}} {!! $selection['voluntary'] ? "(Voluntário)" : "" !!}\\ @endforeach} &
    \makecell[l]{@foreach($row['selections'] as $selection) {!! \App\Services\LatexEscaper::escape($selection['course']) !!}\\ @endforeach}
    \\
    \midrule
@endforeach
\end{longtable}
\end{footnotesize}

\pagebreak
@endif
@endforeach
\end{landscape}
@endif

\end{document}
