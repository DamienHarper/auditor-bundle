<?php

declare(strict_types=1);
use DAMA\DoctrineTestBundle\DAMADoctrineTestBundle;
use DH\AuditorBundle\DHAuditorBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\UX\TwigComponent\TwigComponentBundle;
use Symfonycasts\TailwindBundle\SymfonycastsTailwindBundle;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

return [
    FrameworkBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    TwigBundle::class => ['all' => true],
    SecurityBundle::class => ['all' => true],
    DHAuditorBundle::class => ['all' => true],
    TwigExtraBundle::class => ['all' => true],
    SymfonycastsTailwindBundle::class => ['all' => true],
    TwigComponentBundle::class => ['all' => true],
    // environment of the tests of AuditAssertionsTrait (tests/Test/)
    DAMADoctrineTestBundle::class => ['assertions' => true],
    // environment of the tests of the EasyAdmin integration (tests/EasyAdmin/)
    EasyAdminBundle::class => ['easyadmin' => true],
    // environment of the tests of the panel of the profiler (tests/Profiler/)
    WebProfilerBundle::class => ['profiler' => true, 'profiler_audit' => true],
];
