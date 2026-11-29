\documentclass[12pt, portuguese, a4paper, pdftex, fleqn]{article}
\usepackage{adjustbox}
\usepackage[portuguese]{babel}
\usepackage[scaled=.92]{helvet}
\usepackage{fancyhdr}
\usepackage{float}
\usepackage{setspace}
\usepackage[hidelinks]{hyperref}
\usepackage[svgnames,table]{xcolor}
\usepackage{booktabs, makecell, longtable}
\usepackage[a4paper,inner=1.5cm,outer=1.5cm,top=1cm,bottom=1cm,bindingoffset=0cm]{geometry}
\usepackage{blindtext}
\geometry{textwidth=\paperwidth, textheight=\paperheight, noheadfoot, nomarginpar}

\renewcommand{\familydefault}{\sfdefault}

\pagestyle{fancy}
\fancyhead{}
\renewcommand{\headrulewidth}{0pt}
\doublespacing

\rightskip=0pt
\hyphenpenalty=10000
\exhyphenpenalty=10000
\tolerance=3000
\emergencystretch=2em

\begin{document}

\begin{center}
  
\begin{minipage}{0.55\textwidth}
\begin{figure}[H]
 \includegraphics[width=8cm]{{!! 'images/logo_ime_completo.png' !!}}
\end{figure}
\end{minipage} \hfill
\begin{minipage}{0.2\textwidth}
\begin{figure}[H]
 \includegraphics[scale=0.45]{{!! 'images/logo_usp.jpg' !!}}
\end{figure}
\end{minipage}\\[2cm]
     
   {\fontsize{40}{48} \textbf{ATESTADO}}\\[5cm]

   \end{center}
   \hspace{2cm} Atestamos para os devidos fins que \textbf{{!! \App\Services\LatexEscaper::escape($selection->student->nome_exibicao) !!}}
   é {!! $selection->student->getSexo() == "F" ? "aluna-monitora" : "aluno-monitor" !!}
  do Instituto de Matemática, Estatística e Ciência da Computação da Universidade de São Paulo, sem vínculo
  empregatício, até o final do {!! \App\Services\LatexEscaper::escape($selection->schoolclass->schoolterm->period) !!} de {!! \App\Services\LatexEscaper::escape((string) $selection->schoolclass->schoolterm->year) !!}, 
  junto à disciplina “\textbf{{!! \App\Services\LatexEscaper::escape($selection->schoolclass->coddis) !!} - {!! \App\Services\LatexEscaper::escape($selection->schoolclass->nomdis) !!}}”, sob a responsabilidade 
  {!! $selection->requisition->instructor->getPronounTreatment() == "Prof. Dr. " ? "do" : "da" !!}
  {!! \App\Services\LatexEscaper::escape($selection->requisition->instructor->getPronounTreatment() . $selection->requisition->instructor->nome_exibicao) !!}.
  \\[3cm]
\begin{flushright}
  @php
    $meses = ["01"=>"janeiro", "02"=>"fevereiro", "03"=>"março", "04"=>"abril", "05"=>"maio", "06"=>"junho", "07"=>"julho", "08"=>"agosto", "09"=>"setembro", "10"=>"outubro", "11"=>"novembro", "12"=>"dezembro"];
  @endphp
  São Paulo, {!! date("d") . " de " . $meses[date("m")] . " de " . date("Y") !!}
\end{flushright}

\vspace{3cm}
\begin{flushright}
  {\normalsize {!! \App\Services\LatexEscaper::escape(config("certificate.coordination_name")) !!}}\\
  {\small {!! \App\Services\LatexEscaper::escape(config("certificate.coordination_role")) !!}}
\end{flushright}
\vspace{1.5cm}

\vfill
\begin{figure}[H]
 \includegraphics[scale=0.4]{{!! 'images/footer.png' !!}}
\end{figure}
\thispagestyle{empty}
\pagebreak
\end{document}
