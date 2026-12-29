<?php
/*
 * This file is part of jbtronics/settings-bundle (https://github.com/jbtronics/settings-bundle).
 *
 * Copyright (c) 2024 Jan Böhmer
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

namespace Jbtronics\SettingsBundle\Tests\Form;

use Jbtronics\SettingsBundle\Form\SettingsFormBuilderInterface;
use Jbtronics\SettingsBundle\Form\SettingsFormFactoryInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Jbtronics\SettingsBundle\Metadata\ParameterMetadata;
use Jbtronics\SettingsBundle\ParameterTypes\StringType;
use Jbtronics\SettingsBundle\Tests\TestApplication\Settings\GuessableSettings;
use Jbtronics\SettingsBundle\Tests\TestApplication\Settings\SimpleSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Tests the behavior of the settings forms, when (empty) data is submitted
 */
class SettingsFormSubmitTest extends KernelTestCase
{
    private SettingsFormFactoryInterface $formFactory;
    private SettingsManagerInterface $settingsManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->formFactory = self::getContainer()->get(SettingsFormFactoryInterface::class);
        $this->settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
    }

    /**
     * @dataProvider emptyValueProvider
     */
    public function testEmptyValueForNonNullableParameter(?string $emptyValue): void
    {
        $settings = $this->settingsManager->createTemporaryCopy(SimpleSettings::class);
        $form = $this->formFactory->createSettingsFormBuilder($settings, formOptions: ['csrf_protection' => false])->getForm();

        $form->submit(['value1' => $emptyValue, 'value2' => '5']);

        $this->assertFalse($form->isValid());
        $this->assertCount(1, $form->getErrors(true));
        $this->assertCount(1, $form->get('value1')->getErrors());
        $this->assertSame('This value should not be blank.', $form->get('value1')->getErrors()[0]->getMessage());

        //The old value must be kept, the other fields are written
        $this->assertSame('default', $settings->getValue1());
        $this->assertSame(5, $settings->getValue2());
    }

    public static function emptyValueProvider(): \Generator
    {
        yield 'empty string' => [''];
        yield 'only whitespace' => [' '];
        yield 'missing' => [null];
    }

    public function testEmptyValueForNullableAndBoolParameter(): void
    {
        $settings = $this->settingsManager->createTemporaryCopy(SimpleSettings::class);
        $settings->setValue2(5);
        $settings->setValue3(true);
        $form = $this->formFactory->createSettingsFormBuilder($settings, formOptions: ['csrf_protection' => false])->getForm();

        //An unchecked checkbox is not submitted at all
        $form->submit(['value1' => 'test', 'value2' => '']);

        $this->assertTrue($form->isValid());
        $this->assertSame('test', $settings->getValue1());
        $this->assertNull($settings->getValue2());
        $this->assertFalse($settings->getValue3());
    }

    public function testEmptyValueForNonNullableEnum(): void
    {
        $settings = $this->settingsManager->createTemporaryCopy(GuessableSettings::class);
        $old = $settings->enum;
        $form = $this->formFactory->createSettingsFormBuilder($settings, formOptions: ['csrf_protection' => false])->getForm();

        $form->submit(['string' => 'test', 'enum' => '']);

        $this->assertFalse($form->isValid());
        $this->assertCount(1, $form->get('enum')->getErrors());
        $this->assertSame($old, $settings->enum);
    }

    public function testEmptyDataOptionAllowsEmptyString(): void
    {
        $settings = $this->settingsManager->createTemporaryCopy(SimpleSettings::class);
        $form = $this->createValue1Form($settings, formOptions: ['empty_data' => '']);

        $form->submit(['value1' => '']);

        $this->assertTrue($form->isValid());
        $this->assertSame('', $settings->getValue1());
    }

    /**
     * Unmapped fields are never written to the settings object, so an empty value must not cause an error
     */
    public function testEmptyValueForUnmappedField(): void
    {
        $settings = $this->settingsManager->createTemporaryCopy(SimpleSettings::class);
        $form = $this->createValue1Form($settings, formOptions: ['mapped' => false, 'required' => false]);

        $form->submit(['value1' => '']);

        $this->assertTrue($form->isValid());
        $this->assertSame('default', $settings->getValue1());
    }

    /**
     * Form types can convert null to a valid value with their own model transformers
     */
    public function testModelTransformerOfFormTypeIsAppliedFirst(): void
    {
        $type = new class extends AbstractType {
            public function buildForm(FormBuilderInterface $builder, array $options): void
            {
                $builder->addModelTransformer(new CallbackTransformer(
                    static fn (?string $value): ?string => $value,
                    static fn (?string $value): string => $value ?? 'fallback',
                ));
            }

            public function getParent(): string
            {
                return TextType::class;
            }
        };

        $settings = $this->settingsManager->createTemporaryCopy(SimpleSettings::class);
        $form = $this->createValue1Form($settings, formType: $type::class);

        $form->submit(['value1' => '']);

        $this->assertTrue($form->isValid());
        $this->assertSame('fallback', $settings->getValue1());
    }

    /**
     * Creates a form, which only contains the value1 parameter with the given form type and options
     */
    private function createValue1Form(SimpleSettings $settings, ?string $formType = null, array $formOptions = []): FormInterface
    {
        $parameter = new ParameterMetadata(
            SimpleSettings::class,
            'value1',
            StringType::class,
            nullable: false,
            formType: $formType,
            formOptions: $formOptions,
        );

        $builder = self::getContainer()->get(FormFactoryInterface::class)
            ->createBuilder(data: $settings, options: ['csrf_protection' => false]);
        self::getContainer()->get(SettingsFormBuilderInterface::class)->addSettingsParameter($builder, $parameter);

        return $builder->getForm();
    }
}
